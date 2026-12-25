<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Database;

use BugCapsule\Tracing\Span;

/**
 * Open spans of one database connection inside the current request or job.
 *
 * @internal QueryTracer
 */
final class ConnectionState
{
    /** @var list<array{0: Span, 1: string}> open query spans, oldest first, with their in-memory shape key */
    public array $queries = [];
    /** @var list<array{0: Span, 1: int}> open DB transaction spans, outermost first, with their level */
    public array $transactions = [];

    public function __construct(public readonly string $system)
    {
    }
}
