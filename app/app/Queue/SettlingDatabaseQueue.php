<?php

namespace App\Queue;

use App\Jobs\DispatchGuard;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\DatabaseQueue;

/**
 * The database queue, which shares its connection with the jobs it runs. Before it takes a job
 * off its table or puts one back, it rolls back whatever transaction the job left open: on a
 * failed transaction those statements would be refused, and inside an open one they would be
 * undone when the worker ends. This also holds where no job code runs again, as when a job is
 * failed from the worker's timeout handler.
 *
 * A job that acknowledges or releases itself from inside its own `handle()` is left alone: its
 * transaction is still its own, and the queue's statement joins it, as the framework has it.
 */
final class SettlingDatabaseQueue extends DatabaseQueue
{
    // How deep in transactions the connection was when the job was taken; a worker starts at none.
    private int $outside = 0;

    private ?Job $taken = null;

    public function pop($queue = null)
    {
        $this->outside = $this->database->transactionLevel();

        return $this->taken = parent::pop($queue);
    }

    public function deleteReserved($queue, $id)
    {
        $this->settle();

        parent::deleteReserved($queue, $id);
    }

    public function deleteAndRelease($queue, $job, $delay)
    {
        $this->settle();

        parent::deleteAndRelease($queue, $job, $delay);
    }

    private function settle(): void
    {
        // Inside handle(), unless the job has been failed over its head, which is what a timeout does.
        if ($this->container->make(DispatchGuard::class)->anyRunning() && $this->taken?->hasFailed() !== true) {
            return;
        }

        while ($this->database->transactionLevel() > $this->outside) {
            $this->database->rollBack();
        }
    }
}
