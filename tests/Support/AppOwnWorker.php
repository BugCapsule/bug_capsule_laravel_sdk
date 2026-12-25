<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support;

use Illuminate\Queue\Worker;

/** An application's (or another package's) own queue worker class. */
final class AppOwnWorker extends Worker
{
    /** Installs it as "queue.worker" from the app's environment (before the package boots). */
    public static function bindIn(\Illuminate\Contracts\Container\Container $app): void
    {
        $app->extend('queue.worker', static function (Worker $w): Worker {
            $own = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
            \Closure::bind(static function (Worker $from, Worker $to): void {
                foreach (get_object_vars($from) as $k => $v) {
                    $to->{$k} = $v;
                }
            }, null, Worker::class)($w, $own);

            return $own;
        });
    }
}
