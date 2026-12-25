<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support;

use BugCapsule\BugCapsule;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Fixture job for the queue tracing tests (synthetic data only).
 *
 * Modes: ok, fail (always throws), fail-once (throws on attempt 1),
 * release-once (releases itself on attempt 1, then succeeds), sleep (sleeps
 * $seconds, for worker timeouts in child processes), dispatch (dispatches an
 * "ok" ProbeJob from inside the job), report (report()s a handled exception
 * and succeeds), exit (exit(7) inside the job, in child processes only).
 *
 * $secret is a job property (serialized into the host's payload by Laravel);
 * $label, when set, is the job's displayName() (free text chosen by an app).
 */
class ProbeJob implements ShouldQueue
{
    use Batchable;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** Traceparent seen inside handle(), per run (in-process tests). @var list<?string> */
    public static array $seen = [];

    public int $backoff = 0;

    public function __construct(
        public string $mode = 'ok',
        public int $tries = 1,
        public string $secret = '',
        public ?string $label = null,
        public int $seconds = 0,
    ) {
    }

    public function displayName(): string
    {
        return $this->label ?? static::class;
    }

    public function handle(): void
    {
        self::$seen[] = BugCapsule::getTraceparent();
        $attempt = $this->job?->attempts() ?? 1;
        switch ($this->mode) {
            case 'fail':
                throw new FixtureException('probe failed ' . Routes::CANARY . ' ' . $this->secret);
            case 'fail-once':
                if ($attempt === 1) {
                    throw new FixtureException('probe failed once ' . Routes::CANARY);
                }

                return;
            case 'release-once':
                if ($attempt === 1) {
                    $this->release(0);
                }

                return;
            case 'sleep':
                sleep($this->seconds);

                return;
            case 'dispatch':
                static::dispatch('ok');

                return;
            case 'exit':
                exit(7);
            case 'report':
                report(new FixtureException('handled in job ' . Routes::CANARY));

                return;
        }
    }
}
