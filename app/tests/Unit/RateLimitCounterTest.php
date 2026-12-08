<?php

use App\Http\Middleware\CountFirstThrottle;
use App\Support\DatabaseRateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

// What the table holds for a key: its HMAC under the application key.
function storedKey(string $key): string
{
    return hash_hmac('sha256', $key, config('app.key'));
}

beforeEach(function () {
    $this->freezeSecond();
    $this->limiter = app(DatabaseRateLimiter::class);
});

it('is the limiter and the throttle every route gets', function () {
    expect(RateLimiter::getFacadeRoot())->toBe($this->limiter)
        ->and(app(ThrottleRequests::class))->toBeInstanceOf(CountFirstThrottle::class);
});

it('starts a window with the first hit and returns each new count with the window end', function () {
    $first = $this->limiter->count('k', 60);
    $this->travel(10)->seconds();
    $second = $this->limiter->count('k', 60);

    expect([$first->hits, $first->retryAfter()])->toBe([1, 60])
        ->and([$second->hits, $second->retryAfter()])->toBe([2, 50])
        ->and($second->resetsAt)->toBe($first->resetsAt)
        ->and($this->limiter->attempts('k'))->toBe(2)
        ->and($this->limiter->remaining('k', 5))->toBe(3)
        ->and($this->limiter->availableIn('k'))->toBe(50);
});

it('restarts the count when the window has ended, and does not carry the old one', function () {
    foreach (range(1, 7) as $hit) {
        $this->limiter->hit('k', 60);
    }

    $this->travel(59)->seconds();
    expect($this->limiter->hit('k', 60))->toBe(8);

    // The window ends at its 60th second: from there an ended window reads as empty and the next hit is the first.
    $this->travel(1)->seconds();
    expect($this->limiter->attempts('k'))->toBe(0)
        ->and($this->limiter->availableIn('k'))->toBe(0);

    $restarted = $this->limiter->count('k', 60);
    expect([$restarted->hits, $restarted->retryAfter()])->toBe([1, 60]);
});

it('keeps keys apart and stores them only as a keyed hash', function () {
    $this->limiter->hit('failed-auth:203.0.113.7', 60);
    $this->limiter->hit('failed-auth:203.0.113.7', 60);
    $this->limiter->hit('failed-auth:203.0.113.8', 60);

    $stored = DB::table('rate_limits')->pluck('key')->sort()->values()->all();

    expect($this->limiter->attempts('failed-auth:203.0.113.7'))->toBe(2)
        ->and($this->limiter->attempts('failed-auth:203.0.113.8'))->toBe(1)
        ->and($stored)->toBe(collect([storedKey('failed-auth:203.0.113.7'), storedKey('failed-auth:203.0.113.8')])->sort()->values()->all())
        // A plain hash of the address, which anyone could make, is not what is kept.
        ->and($stored)->not->toContain(hash('sha256', 'failed-auth:203.0.113.7'));
});

it('takes the decay as seconds, an interval or a moment', function () {
    expect($this->limiter->count('a', 30)->retryAfter())->toBe(30)
        ->and($this->limiter->count('b', new DateInterval('PT2M'))->retryAfter())->toBe(120)
        ->and($this->limiter->count('c', now()->addSeconds(5))->retryAfter())->toBe(5);
});

it('counts a refused attempt and runs the callback only within the limit', function () {
    $runs = 0;
    $work = function () use (&$runs): void {
        $runs++;
    };
    $attempt = fn () => $this->limiter->attempt('k', 2, $work);

    expect([$attempt(), $attempt(), $attempt()])->toBe([true, true, false])
        ->and($runs)->toBe(2)
        ->and($this->limiter->attempts('k'))->toBe(3)
        ->and($this->limiter->tooManyAttempts('k', 3))->toBeTrue();
});

it('resets a count within its window, and clears a key whole', function () {
    $this->limiter->hit('k', 60);
    $this->limiter->hit('k', 60);
    $this->travel(20)->seconds();

    $this->limiter->resetAttempts('k');
    expect($this->limiter->attempts('k'))->toBe(0)
        ->and($this->limiter->count('k', 60)->retryAfter())->toBe(40);

    $this->limiter->clear('k');
    expect($this->limiter->count('k', 60)->retryAfter())->toBe(60);
});

it('prunes ended windows only, on the schedule', function () {
    $this->limiter->hit('old', 10);
    $this->limiter->hit('current', 60);
    $this->travel(10)->seconds();

    expect($this->limiter->prune())->toBe(1)
        ->and(DB::table('rate_limits')->count())->toBe(1)
        ->and($this->limiter->attempts('current'))->toBe(1);

    $this->limiter->hit('old', 10);
    $this->travel(10)->seconds();
    // The schedule is read as `schedule:run` reads it.
    Artisan::call('schedule:list');
    $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => $event->description === 'rate-limits:prune');
    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('*/10 * * * *');
    $event->run(app());

    expect(DB::table('rate_limits')->pluck('key')->all())->toBe([storedKey('current')]);
});

it('answers with the limit and what this request left of the tightest one', function () {
    config(['limits.api.per_token' => 3, 'limits.api.per_user' => 4]);
    $actor = actor();
    $second = tokenFor($actor->workspace, $actor->user)->plainText;

    call($actor->token, 'GET', 'api/v1/me')->assertOk()
        ->assertHeader('X-RateLimit-Limit', 3)->assertHeader('X-RateLimit-Remaining', 2);
    call($actor->token, 'GET', 'api/v1/me');
    call($second, 'GET', 'api/v1/me');
    // The second token has 1 left of its own; the person has none left, and that is the lower.
    call($second, 'GET', 'api/v1/me')->assertOk()
        ->assertHeader('X-RateLimit-Limit', 4)->assertHeader('X-RateLimit-Remaining', 0);
});

it('names, in a refusal, the limit that frees up last', function () {
    config(['limits.api.per_token' => 1, 'limits.api.per_user' => 2]);
    $actor = actor();
    $second = tokenFor($actor->workspace, $actor->user)->plainText;

    // The person's window starts now, the second token's 30 seconds later.
    call($actor->token, 'GET', 'api/v1/me')->assertOk();
    $this->travel(30)->seconds();
    call($second, 'GET', 'api/v1/me')->assertOk();

    // Both are over: the person's frees in 30 seconds, the token's in 60.
    $refused = call($second, 'GET', 'api/v1/me')->assertStatus(429)
        ->assertHeader('Retry-After', 60)->assertHeader('X-RateLimit-Limit', 1)->assertHeader('X-RateLimit-Remaining', 0);
    expect((int) $refused->headers->get('X-RateLimit-Reset'))->toBe(now()->getTimestamp() + 60);

    // A refused request counted against every limit, so each refuses on its own as well.
    expect($this->limiter->attempts(md5('api'.'token:'.$actor->tokenId)))->toBe(1)
        ->and($this->limiter->attempts(md5('api'.'user:'.$actor->user->id)))->toBe(3);
});

it('refuses a limit that would count only after the answer', function () {
    RateLimiter::for('after-the-answer', fn () => Limit::perMinute(1)->after(fn () => true));

    expect(fn () => app(ThrottleRequests::class)->handle(Request::create('/'), fn () => new Response, 'after-the-answer'))
        ->toThrow(LogicException::class);
});
