<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Queue;

use BugCapsule\Laravel\Integration;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;

/**
 * Laravel's queue worker with each job run (Worker::runJob(): the
 * JobProcessing event, the job, Laravel's failure handling, and Laravel's
 * report() of the job's exception) inside Integration::runQueueJob(): one
 * isolated BugCapsule scope per job and, with queue.tracing on, one
 * "queue.process" transaction per delivery attempt, then a flush bounded by
 * close_timeout.
 *
 * Laravel decides alone whether a job exception is reported (dontReport,
 * map(), throttleUsing(), reportable() stop callbacks, Worker report
 * callbacks); the package only captures what reaches the exception handler,
 * like on the HTTP path. Retries, releases, failed jobs, unique locks and
 * batches are the parent's code, unchanged.
 *
 * Installed by the provider only when the container's "queue.worker" is
 * exactly Illuminate\Queue\Worker (an application's own worker class is left
 * alone).
 */
class IsolatingWorker extends Worker
{
    private ?Integration $bugcapsule = null;

    /** A copy of $worker (same queue manager, events, handler, callbacks) that isolates jobs. */
    public static function fromWorker(Worker $worker, Integration $integration): static
    {
        $copy = (new \ReflectionClass(static::class))->newInstanceWithoutConstructor();
        // Worker's own (also private) properties, copied in Worker's scope.
        \Closure::bind(static function (Worker $from, Worker $to): void {
            foreach (get_object_vars($from) as $name => $value) {
                $to->{$name} = $value;
            }
        }, null, Worker::class)($worker, $copy);
        $copy->bugcapsule = $integration;

        return $copy;
    }

    /**
     * @param \Illuminate\Contracts\Queue\Job $job
     * @param string $connectionName
     * @return void
     */
    protected function runJob($job, $connectionName, WorkerOptions $options)
    {
        if ($this->bugcapsule === null) {
            parent::runJob($job, $connectionName, $options);

            return;
        }
        $this->bugcapsule->runQueueJob($job, (string) $connectionName, (int) $options->maxTries, function () use ($job, $connectionName, $options): void {
            parent::runJob($job, $connectionName, $options);
        });
    }
}
