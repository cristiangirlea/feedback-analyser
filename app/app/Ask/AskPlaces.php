<?php

namespace App\Ask;

use App\Models\Question;
use App\Support\DatabaseRole;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;

final readonly class AskPlaces
{
    private const int PLACES = 3;

    public function __construct(private Connection $database, private ConnectionFactory $connections) {}

    /** @param Closure(): Question $answer */
    public function run(int $user, Closure $answer): ?Question
    {
        // Advisory locks are reentrant, so each request owns a separate session until it finishes.
        $session = $this->connections->make($this->database->getConfig());
        try {
            DatabaseRole::assertSafe($session->getPdo());
            // The two signed halves cover a bigint user id. A negative first half is free for places.
            $lock = 'select pg_try_advisory_lock(?::integer, ?::integer)';
            if (! $session->scalar($lock, [$user >> 32, $user << 32 >> 32], false)) {
                return null;
            }

            for ($place = 1; $place <= self::PLACES; $place++) {
                if ($session->scalar($lock, [-1, $place], false)) {
                    return $answer();
                }
            }

            return null;
        } finally {
            $session->disconnect();
        }
    }
}
