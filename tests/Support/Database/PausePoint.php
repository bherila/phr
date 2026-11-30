<?php

namespace Tests\Support\Database;

use Throwable;

/** Where UsesSecondConnection::pauseAfter() held the first session, and what failed there. */
final class PausePoint
{
    public bool $reached = false;

    public ?Throwable $failure = null;
}
