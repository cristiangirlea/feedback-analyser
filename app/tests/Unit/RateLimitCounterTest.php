<?php

use App\Http\Middleware\ReservingThrottle;
use App\Support\BootChecks;
use App\Support\DatabaseRateLimiter;
use App\Support\GateLimit;
use App\Support\RateBudget;
use App\Support\RateCount;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

// What the table holds for a key: its HMAC under the application key.
function storedKey(string $key): string
{
    return hash_hmac('sha256', $key, config('app.key'));
}

// A key's window end, in microseconds by the database's clock, and that clock now.
function windowEnd(string $key): int
{
    return (int) DB::selectOne('select (extract(epoch from resets_at) * 1000000)::bigint as e from rate_limits where key = ?', [storedKey($key)])->e;
}

function databaseNow(): int
{
    return (int) DB::selectOne('select (extract(epoch from clock_timestamp()) * 1000000)::bigint as n')->n;
}

beforeEach(function () {
    $this->limiter = app(DatabaseRateLimiter::class);
});

it('is the limiter and the throttle every route gets', function () {
    expect(RateLimiter::getFacadeRoot())->toBe($this->limiter)
        ->and(app(ThrottleRequests::class))->toBeInstanceOf(ReservingThrottle::class);
});

it('starts a window with the first hit, by the database clock to the microsecond', function () {
    $before = databaseNow();
    $first = $this->limiter->count('k', 60);
    $after = databaseNow();

    expect($first->hits)->toBe(1)
        ->and($first->resetsAtMicroseconds)->toBeGreaterThanOrEqual($before + 60_000_000)->toBeLessThanOrEqual($after + 60_000_000)
        ->and($first->resetsAtMicroseconds)->toBe(windowEnd('k'));

    passRateLimitTime(10);
    $second = $this->limiter->count('k', 60);

    expect($second->hits)->toBe(2)
        ->and($second->resetsAtMicroseconds)->toBe(windowEnd('k'))
        ->and($this->limiter->attempts('k'))->toBe(2)
        ->and($this->limiter->remaining('k', 5))->toBe(3)
        ->and($this->limiter->availableIn('k'))->toBeGreaterThanOrEqual(49)->toBeLessThanOrEqual(50);
});

it('restarts the count when the window has ended, and does not carry the old one', function () {
    foreach (range(1, 7) as $hit) {
        $this->limiter->hit('k', 60);
    }

    passRateLimitTime(59);
    expect($this->limiter->hit('k', 60))->toBe(8);

    passRateLimitTime(1.5);
    expect($this->limiter->attempts('k'))->toBe(0)
        ->and($this->limiter->availableIn('k'))->toBe(0);

    $before = databaseNow();
    $restarted = $this->limiter->count('k', 60);
    expect($restarted->hits)->toBe(1)
        ->and($restarted->resetsAtMicroseconds)->toBeGreaterThanOrEqual($before + 60_000_000);
});

it('takes every slot of a reservation or none, and a refused one creates no row', function () {
    $budgets = [new RateBudget('a', 2, 60), new RateBudget('b', 1, 60)];

    expect($this->limiter->reserve($budgets)->admitted)->toBeTrue();

    $refused = $this->limiter->reserve([...$budgets, new RateBudget('fresh', 5, 60)]);

    expect($refused->admitted)->toBeFalse()
        // As they stand: the refused request is in none of them.
        ->and(array_map(fn ($count) => $count->hits, $refused->counts))->toBe([1, 1, 0])
        ->and($this->limiter->attempts('a'))->toBe(1)
        ->and($this->limiter->attempts('b'))->toBe(1)
        ->and(DB::table('rate_limits')->where('key', storedKey('fresh'))->exists())->toBeFalse();
});

it('locks the counters in one order whatever the order of the limits', function () {
    $locked = [];
    DB::listen(function (QueryExecuted $query) use (&$locked): void {
        // Each counter's first lock; a new key is inserted after it and locked by that.
        if (str_ends_with(trim($query->sql), 'for update')) {
            $locked[] = $query->bindings[0];
        }
    });

    $this->limiter->reserve([new RateBudget('x', 5, 60), new RateBudget('y', 5, 60)]);
    $this->limiter->reserve([new RateBudget('y', 5, 60), new RateBudget('x', 5, 60)]);

    expect(array_slice($locked, 0, 2))->toBe(array_slice($locked, 2, 2))
        ->and(array_slice($locked, 0, 2))->toBe(collect([storedKey('x'), storedKey('y')])->sort()->values()->all());
});

it('leaves nothing charged when the database fails part-way', function () {
    $this->limiter->count('first', 60);
    DB::listen(function (QueryExecuted $query): void {
        if (str_starts_with(trim($query->sql), 'update rate_limits set hits = ?') && $query->bindings[2] === collect([storedKey('first'), storedKey('second')])->sort()->last()) {
            throw new QueryException('pgsql', $query->sql, [], new RuntimeException('refused for the test'));
        }
    });

    expect(fn () => $this->limiter->reserve([new RateBudget('first', 5, 60), new RateBudget('second', 5, 60)]))->toThrow(QueryException::class);

    expect($this->limiter->attempts('first'))->toBe(1)
        ->and(DB::table('rate_limits')->where('key', storedKey('second'))->exists())->toBeFalse();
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

it('takes the decay as seconds or an interval, and refuses a moment from this server\'s clock', function () {
    $now = databaseNow();

    expect(intdiv($this->limiter->count('a', 30)->resetsAtMicroseconds - $now, 1_000_000))->toBe(30)
        ->and(intdiv($this->limiter->count('b', new DateInterval('PT2M'))->resetsAtMicroseconds - $now, 1_000_000))->toBe(120)
        ->and(fn () => $this->limiter->hit('c', now()->addSeconds(5)))->toThrow(InvalidArgumentException::class);
});

it('runs the callback only within the limit, and does not count a refused attempt', function () {
    $runs = 0;
    $work = function () use (&$runs): void {
        $runs++;
    };
    $attempt = fn () => $this->limiter->attempt('k', 2, $work);

    expect([$attempt(), $attempt(), $attempt()])->toBe([true, true, false])
        ->and($runs)->toBe(2)
        ->and($this->limiter->attempts('k'))->toBe(2)
        ->and($this->limiter->tooManyAttempts('k', 2))->toBeTrue();
});

it('resets a count within its window, and clears a key whole', function () {
    $this->limiter->hit('k', 60);
    $this->limiter->hit('k', 60);
    $end = windowEnd('k');

    $this->limiter->resetAttempts('k');
    expect($this->limiter->attempts('k'))->toBe(0)
        ->and($this->limiter->count('k', 60)->resetsAtMicroseconds)->toBe($end);

    $this->limiter->clear('k');
    expect($this->limiter->count('k', 60)->resetsAtMicroseconds)->toBeGreaterThan($end);
});

it('prunes ended windows only, by the database clock, on the schedule', function () {
    $this->limiter->hit('old', 10);
    $this->limiter->hit('current', 60);
    passRateLimitTime(10);

    expect($this->limiter->prune())->toBe(1)
        ->and(DB::table('rate_limits')->count())->toBe(1)
        ->and($this->limiter->attempts('current'))->toBe(1);

    $this->limiter->hit('old', 10);
    passRateLimitTime(10);
    // The schedule is read as `schedule:run` reads it.
    Artisan::call('schedule:list');
    $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => $event->description === 'rate-limits:prune');
    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('*/10 * * * *');
    $event->run(app());

    expect(DB::table('rate_limits')->pluck('key')->all())->toBe([storedKey('current')]);
});

it('sends every statement to the write connection, even where reads are split off', function () {
    // Reads would go to a host that does not exist, so any statement sent there fails.
    $default = config('database.connections.'.DB::getDefaultConnection());
    config(['database.connections.limiter-split' => [
        ...$default,
        'read' => ['host' => ['read-replica.example.invalid']],
        'write' => ['host' => [$default['host']]],
        'sticky' => false,
    ]]);
    $limiter = new DatabaseRateLimiter(app('cache')->store(), app(DatabaseManager::class), fn (): string => config('app.key'), 'limiter-split');

    // Its own session commits, so the key is its own and is cleared after.
    try {
        expect($limiter->reserve([new RateBudget('split-connection', 5, 60)])->admitted)->toBeTrue()
            ->and($limiter->attempts('split-connection'))->toBe(1)
            ->and($limiter->availableIn('split-connection'))->toBeGreaterThan(0)
            ->and($limiter->ready())->toBeTrue()
            ->and($limiter->prune())->toBeGreaterThanOrEqual(0);
    } finally {
        $limiter->clear('split-connection');
        DB::purge('limiter-split');
    }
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

it('names, in a refusal, the latest end of the counters that stay full', function () {
    config(['limits.api.per_token' => 1, 'limits.api.per_user' => 2]);
    $actor = actor();
    $issued = tokenFor($actor->workspace, $actor->user);
    $second = $issued->plainText;
    $tokenKey = md5('api'.'token:'.$actor->tokenId);
    $personKey = md5('api'.'user:'.$actor->user->id);

    // The person's window starts 30 seconds before the second token's.
    call($actor->token, 'GET', 'api/v1/me')->assertOk();
    passRateLimitTime(30);
    call($second, 'GET', 'api/v1/me')->assertOk();
    $secondKey = md5('api'.'token:'.$issued->token->id);

    // The person is over and frees up in 30 seconds; the second token is exactly full and frees up in 60.
    $refused = call($second, 'GET', 'api/v1/me')->assertStatus(429)
        ->assertHeader('X-RateLimit-Limit', 1)->assertHeader('X-RateLimit-Remaining', 0);
    $end = windowEnd($secondKey);

    expect(windowEnd($personKey))->toBeLessThan($end)
        ->and((int) $refused->headers->get('X-RateLimit-Reset'))->toBe(intdiv($end + 999_999, 1_000_000))
        ->and((int) $refused->headers->get('Retry-After'))->toBeGreaterThanOrEqual(59)->toBeLessThanOrEqual(60)
        // The refused request is in no counter.
        ->and($this->limiter->attempts($tokenKey))->toBe(1)
        ->and($this->limiter->attempts($secondKey))->toBe(1)
        ->and($this->limiter->attempts($personKey))->toBe(2);
});

it('gives the retry time from when the answer is built, not from when the request was decided', function () {
    config(['limits.api.per_token' => 1, 'limits.api.per_user' => 100]);
    $actor = actor();

    call($actor->token, 'GET', 'api/v1/me')->assertOk();
    // The window has 20 seconds left when the request is decided.
    passRateLimitTime(40);
    $end = windowEnd(md5('api'.'token:'.$actor->tokenId));

    // Two seconds pass between the refusal and the answer; a time taken at the decision would still say 20.
    $paused = false;
    Event::listen(TransactionRolledBack::class, function () use (&$paused): void {
        if (! $paused) {
            $paused = true;
            usleep(2_000_000);
        }
    });
    $refused = call($actor->token, 'GET', 'api/v1/me')->assertStatus(429);

    expect((int) $refused->headers->get('Retry-After'))->toBeGreaterThanOrEqual(17)->toBeLessThanOrEqual(18)
        ->and((int) $refused->headers->get('X-RateLimit-Reset'))->toBe(intdiv($end + 999_999, 1_000_000));
});

it('counts the retry time on the clock it is given, and never below 0', function () {
    $count = new RateCount(1, 1, 50_000_000);

    expect($count->retryAfter(40_000_000))->toBe(10)
        ->and($count->retryAfter(40_000_001))->toBe(10)
        ->and($count->retryAfter(49_999_999))->toBe(1)
        ->and($count->retryAfter(50_000_000))->toBe(0)
        ->and($count->retryAfter(60_000_000))->toBe(0);
});

it('writes nothing for a refused request: its counters are locked, none is rewritten', function () {
    $this->limiter->reserve([new RateBudget('full', 1, 60), new RateBudget('room', 5, 60)]);
    $versions = fn (): array => array_map(fn (object $row): array => [$row->key, $row->version], DB::select('select key, xmin::text as version from rate_limits order by key'));
    $writes = fn (): int => (int) DB::selectOne("select n_tup_ins + n_tup_upd + n_tup_del as n from pg_stat_xact_user_tables where relname = 'rate_limits'")->n;
    $before = $versions();
    $written = $writes();

    // Read inside the refused reservation, before its rollback hides what it did.
    $inside = null;
    DB::listen(function (QueryExecuted $query) use (&$inside, $versions): void {
        if ($inside === null && str_contains($query->sql, 'clock_timestamp()')) {
            $inside = [];
            $inside = $versions();
        }
    });

    expect($this->limiter->reserve([new RateBudget('full', 1, 60), new RateBudget('room', 5, 60)])->admitted)->toBeFalse()
        ->and($inside)->toBe($before)
        ->and($versions())->toBe($before)
        ->and($writes())->toBe($written);
});

it('shows only the address budget on a sign-in answer, never the email-wide counters', function () {
    config(['limits.auth.per_address' => 10, 'limits.auth.per_email_and_address' => 5, 'limits.auth.per_email' => 2, 'trustedproxy.proxies' => ['127.0.0.1']]);
    $attempt = fn (string $from) => $this->withHeader('X-Forwarded-For', $from)->postJson('/api/v1/login', ['email' => 'ada@example.test', 'password' => 'wrong-password']);

    $attempt('203.0.113.1')->assertUnauthorized();
    $attempt('203.0.113.1')->assertUnauthorized();

    // From a fresh address the email's own budget is spent, and nothing of it shows, not even when it frees up.
    $attempt('203.0.113.2')->assertStatus(429)
        ->assertHeader('X-RateLimit-Limit', 10)->assertHeader('X-RateLimit-Remaining', 9)
        ->assertHeaderMissing('Retry-After')->assertHeaderMissing('X-RateLimit-Reset');
    $this->withHeader('X-Forwarded-For', '203.0.113.2')->postJson('/api/v1/login', ['email' => 'grace@example.test', 'password' => 'wrong-password'])
        ->assertUnauthorized()->assertHeader('X-RateLimit-Limit', 10)->assertHeader('X-RateLimit-Remaining', 8);
});

it('gives no retry time when a hidden counter refuses, even with the address budget used up by that request', function () {
    config(['limits.auth.per_address' => 3, 'limits.auth.per_email_and_address' => 100, 'limits.auth.per_email' => 2]);
    $attempt = fn () => call(null, 'POST', 'api/v1/login', ['email' => 'ada@example.test', 'password' => 'wrong-password']);

    $attempt()->assertUnauthorized();
    $attempt()->assertUnauthorized();

    // The address takes its last slot and is full; the email's cap refuses, and only it knows when it frees up.
    $attempt()->assertStatus(429)
        ->assertHeader('X-RateLimit-Limit', 3)->assertHeader('X-RateLimit-Remaining', 0)
        ->assertHeaderMissing('Retry-After')->assertHeaderMissing('X-RateLimit-Reset');
});

it('refuses an address at its limit before any email counter is made or touched', function () {
    config(['limits.auth.per_address' => 2]);
    $email = fn (int $n): string => "person{$n}@example.test";
    $attempt = fn (int $n) => call(null, 'POST', 'api/v1/login', ['email' => $email($n), 'password' => 'wrong-password']);

    $attempt(1)->assertUnauthorized();
    $attempt(2)->assertUnauthorized();
    $rows = DB::table('rate_limits')->count();

    $end = windowEnd(md5('auth'.'address:127.0.0.1'));

    foreach (range(3, 12) as $n) {
        // Refused by the budget it shows, so the answer says when that one frees up.
        $refused = $attempt($n)->assertStatus(429)
            ->assertHeader('X-RateLimit-Limit', 2)->assertHeader('X-RateLimit-Remaining', 0)
            ->assertHeader('X-RateLimit-Reset', intdiv($end + 999_999, 1_000_000));
        expect((int) $refused->headers->get('Retry-After'))->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(60);
    }

    expect(DB::table('rate_limits')->count())->toBe($rows)
        ->and($this->limiter->attempts(md5('auth'.'address:127.0.0.1')))->toBe(2);
});

it('counts every admitted credential check, wrong passwords too', function () {
    config(['limits.auth.per_email_and_address' => 3]);

    foreach (range(1, 3) as $n) {
        call(null, 'POST', 'api/v1/login', ['email' => 'ada@example.test', 'password' => 'wrong-password'])->assertUnauthorized();
    }

    expect($this->limiter->attempts(md5('auth'.'email:ada@example.test|127.0.0.1')))->toBe(3)
        ->and($this->limiter->attempts(md5('auth'.'email-anywhere:ada@example.test')))->toBe(3)
        ->and($this->limiter->attempts(md5('auth'.'address:127.0.0.1')))->toBe(3);
});

it('keeps the address budget by its own index when a hidden limit comes before it', function () {
    RateLimiter::for('gate-second', fn () => [Limit::perMinute(1)->by('hidden'), GateLimit::perMinute(3)->by('address')]);
    $handle = fn () => app(ThrottleRequests::class)->handle(Request::create('/'), fn () => new Response, 'gate-second');

    $served = $handle();

    expect($served->headers->get('X-RateLimit-Limit'))->toBe('3')
        ->and($served->headers->get('X-RateLimit-Remaining'))->toBe('2');

    try {
        $handle();
        $this->fail('the hidden budget did not refuse');
    } catch (ThrottleRequestsException $refused) {
        // The address took its slot and shows it; the hidden budget's time stays hidden.
        expect($refused->getHeaders())->toBe(['X-RateLimit-Limit' => 3, 'X-RateLimit-Remaining' => 1]);
    }
});

it('refuses a limit that would count only after the answer', function () {
    RateLimiter::for('after-the-answer', fn () => Limit::perMinute(1)->after(fn () => true));

    expect(fn () => app(ThrottleRequests::class)->handle(Request::create('/'), fn () => new Response, 'after-the-answer'))
        ->toThrow(LogicException::class);
});

it('accepts only a usable application key', function (mixed $key, bool $usable) {
    expect(BootChecks::applicationKeyIsValid($key, 'AES-256-CBC'))->toBe($usable);
})->with([
    'empty' => ['', false],
    'unset' => [null, false],
    'too short' => ['base64:'.base64_encode(str_repeat('k', 16)), false],
    'not base64' => ['base64:not*base64', false],
    'raw 32 bytes' => [str_repeat('k', 32), true],
    'base64 of 32 bytes' => ['base64:'.base64_encode(str_repeat('k', 32)), true],
]);
