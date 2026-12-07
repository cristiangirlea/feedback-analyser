<?php

namespace App\Providers;

use App\Http\Middleware\AuthenticateApiToken;
use App\Logging\RedactSecrets;
use App\Models\ApiToken;
use App\Support\BootChecks;
use App\Support\EmailAddress;
use App\Support\RequestBody;
use App\Support\WorkspaceContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Log\LogManager;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Scoped: a new one for every request and every queue job.
        $this->app->scoped(WorkspaceContext::class);

        $this->redactSecretsInEveryLogChannel();

        BootChecks::run(
            $this->app->environment(),
            Config::boolean('app.debug'),
            Config::get('logging.default'),
            Config::array('logging.channels'),
            $this->app->make(LogManager::class),
        );
    }

    public function boot(): void
    {
        // The token middleware sets the user; without it nobody is signed in.
        Auth::viaRequest('api-token', fn (): null => null);

        $this->configureRateLimiting();
        $this->isolateQueueJobs();
    }

    // A job run in the dispatching process must not inherit that process's workspace.
    private function isolateQueueJobs(): void
    {
        Event::listen(JobProcessing::class, fn () => $this->app->make(WorkspaceContext::class)->suspend());
        Event::listen([JobProcessed::class, JobExceptionOccurred::class], fn () => $this->app->make(WorkspaceContext::class)->resume());
    }

    // Done here and not per channel, so a channel chosen later cannot be left out.
    private function redactSecretsInEveryLogChannel(): void
    {
        foreach (array_keys(Config::array('logging.channels')) as $channel) {
            $taps = Config::array("logging.channels.{$channel}.tap", []);

            if (! in_array(RedactSecrets::class, $taps, true)) {
                Config::set("logging.channels.{$channel}.tap", [...$taps, RedactSecrets::class]);
            }
        }
    }

    private function configureRateLimiting(): void
    {
        RateLimiter::for('auth', $this->authLimits(...));
        RateLimiter::for('api', $this->apiLimits(...));
    }

    /**
     * @return list<Limit>
     */
    private function authLimits(Request $request): array
    {
        // The same value the lookup uses; an address that cannot be one is refused before any key exists.
        $email = EmailAddress::fromBody(RequestBody::of($request));

        $limits = [
            Limit::perMinute(Config::integer('limits.auth.per_email_and_address'))->by('email:'.$email.'|'.$request->ip()),
            Limit::perMinute(Config::integer('limits.auth.per_address'))->by('address:'.$request->ip()),
        ];

        // Holds across addresses, so a spread-out guesser is slowed too. The price: someone who
        // knows an email can keep its owner from signing in for as long as they keep this full.
        if ($email !== '') {
            $limits[] = Limit::perMinute(Config::integer('limits.auth.per_email'))->by('email-anywhere:'.$email);
        }

        return $limits;
    }

    /**
     * @return list<Limit>
     */
    private function apiLimits(Request $request): array
    {
        $token = $request->attributes->get(AuthenticateApiToken::TOKEN_ATTRIBUTE);
        $tokenId = $token instanceof ApiToken ? $token->id : 0;

        return [
            Limit::perMinute(Config::integer('limits.api.per_token'))->by('token:'.$tokenId),
            Limit::perMinute(Config::integer('limits.api.per_user'))->by('user:'.Auth::id()),
        ];
    }
}
