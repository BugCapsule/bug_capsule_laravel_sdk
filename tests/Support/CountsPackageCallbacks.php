<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support;

use BugCapsule\Laravel\BugCapsuleServiceProvider;

trait CountsPackageCallbacks
{
    /** The package's reportable() callbacks on Laravel's own handler (inside any wrapper). */
    protected function packageCallbacks(object $handler): int
    {
        if (property_exists($handler, 'appExceptionHandler')) {
            $handler = (new \ReflectionProperty($handler, 'appExceptionHandler'))->getValue($handler);
        }
        $n = 0;
        foreach ((new \ReflectionProperty(\Illuminate\Foundation\Exceptions\Handler::class, 'reportCallbacks'))->getValue($handler) as $reportable) {
            $callback = (new \ReflectionProperty($reportable, 'callback'))->getValue($reportable);
            if ($callback instanceof \Closure && (new \ReflectionFunction($callback))->getClosureScopeClass()?->getName() === BugCapsuleServiceProvider::class) {
                $n++;
            }
        }

        return $n;
    }
}
