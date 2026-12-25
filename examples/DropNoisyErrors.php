<?php

// Example before_send hook. Copy it to app/BugCapsule/ (namespace
// App\BugCapsule), then set it in the published config/bugcapsule.php:
//
//     'before_send' => App\BugCapsule\DropNoisyErrors::class,
//
// Prefer Laravel's own $dontReport / dontReport() for exceptions you never
// want reported: the package honours them. Use this hook for rules that need
// the event, for example by exception class.

declare(strict_types=1);

namespace App\BugCapsule;

use BugCapsule\EventHint;

final class DropNoisyErrors
{
    /**
     * @param array<string, mixed> $event a scrubbed copy
     * @return array<string, mixed>|null null drops the event
     */
    public function __invoke(array $event, EventHint $hint): ?array
    {
        $type = $event['exception']['values'][0]['type'] ?? null;
        if ($type === 'App\\Exceptions\\SyntheticNoisyException') {
            return null;
        }

        return $event;
    }
}
