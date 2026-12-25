<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support;

use Illuminate\Contracts\Redis\Factory;

/**
 * In-process stand-in for Laravel's "redis" binding: every connection name
 * returns the same recorder. Producer-side tests only (Horizon's RedisQueue
 * push() and later(), Horizon's JobPending/JobPushed listeners): the payload
 * strings Laravel and Horizon hand to Redis are recorded, nothing is
 * stored, no socket is opened. Reads return empty values.
 */
final class FakeRedis implements Factory
{
    /** @var list<array{command: string, args: list<mixed>}> */
    public array $calls = [];

    /** @param string|null $name */
    public function connection($name = null): object
    {
        $calls = &$this->calls;

        return new class ($calls) {
            /** @param list<array{command: string, args: list<mixed>}> $calls */
            public function __construct(private array &$calls)
            {
            }

            /** @param array<array-key, mixed> $args */
            public function __call(string $command, array $args): mixed
            {
                $this->calls[] = ['command' => strtolower($command), 'args' => array_values($args)];

                return match (strtolower($command)) {
                    'smembers', 'zrange', 'lrange', 'hmget', 'pipeline', 'transaction' => [],
                    'incr', 'llen', 'zcard', 'zcount' => 0,
                    default => null,
                };
            }
        };
    }

    /**
     * Job payloads written to the queue (string arguments of the push and
     * delayed-push commands, eval and zadd, that are JSON objects with a
     * "uuid"), in order.
     *
     * @return list<string>
     */
    public function payloads(): array
    {
        $out = [];
        foreach ($this->calls as $call) {
            if ($call['command'] !== 'eval' && $call['command'] !== 'zadd') {
                continue;
            }
            foreach ($call['args'] as $arg) {
                if (\is_string($arg) && str_starts_with($arg, '{') && str_contains($arg, '"uuid":')) {
                    $out[] = $arg;
                }
            }
        }

        return $out;
    }
}
