<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support;

/** Listed in the exception handler's dontReport by the tests that use it. */
final class IgnoredException extends \RuntimeException
{
}
