<?php

namespace App\Workspaces;

use App\Support\DatabaseRole;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\LockedHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Throwable;

/** One export at a time for a workspace, and a few for the whole installation. */
final readonly class ExportSlot
{
    private const int PLACES = 2;

    private const int RETRY_SECONDS = 60;

    /** How long after its deadline a stuck export loses its place. The proxy lets go of its worker first. */
    private const int GRACE_SECONDS = 120;

    private const string KEY = "hashtextextended('workspace-export', ?)";

    public function __construct(private Connection $database, private ConnectionFactory $connections) {}

    /** The session owns the slot: it ends with the session, also when the worker dies. */
    public function take(int $workspace): Connection
    {
        $session = $this->connections->make($this->database->getConfig());
        try {
            DatabaseRole::assertSafe($session->getPdo());
            $session->select("select set_config('idle_session_timeout', ?, false)", [(Config::integer('limits.exports.seconds') + self::GRACE_SECONDS).'s'], false);
            if (! $session->scalar('select pg_try_advisory_lock('.self::KEY.')', [$workspace], false)) {
                throw new ConflictHttpException('An export of this workspace is already in progress.');
            }
            for ($place = 1; $place <= self::PLACES; $place++) {
                // Ask's places use -1 as the first half.
                if ($session->scalar('select pg_try_advisory_lock(-2, ?::integer)', [$place], false)) {
                    return $session;
                }
            }

            throw new TooManyRequestsHttpException(self::RETRY_SECONDS, 'Too many exports are in progress.');
        } catch (Throwable $failure) {
            $session->disconnect();
            throw $failure;
        }
    }

    /** Starts the session's time again, and fails if the slot is already gone. */
    public static function renew(Connection $session): void
    {
        $session->select('select 1', [], false);
    }

    /** Until the erase ends. It never waits, since the erase holds the workspace's row and an export can take minutes. */
    public static function refuseWhileExporting(int $workspace): void
    {
        if (! DB::scalar('select pg_try_advisory_xact_lock('.self::KEY.')', [$workspace], false)) {
            throw new LockedHttpException('An export of this workspace is in progress. Erase it when the export has ended.');
        }
    }
}
