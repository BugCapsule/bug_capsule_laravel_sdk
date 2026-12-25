<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Database;

/**
 * Query-shape counts of one transaction (N+1 indicator). Keys are in-memory
 * hashes; nothing here is exported except the numbers.
 *
 * @internal QueryTracer
 */
final class RepeatCounts
{
    /** @var array<string, int> shape key => executions */
    public array $counts = [];
    /** Shapes that reached the repeat threshold. */
    public int $shapes = 0;
    /** Highest count of a shape at or above the threshold. */
    public int $max = 0;
    /** Counts changed since the transaction tags were last written. */
    public bool $dirty = false;
}
