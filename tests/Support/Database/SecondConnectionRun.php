<?php

namespace Tests\Support\Database;

use Throwable;

/** What a write on UsesSecondConnection's second session returned or threw, and how long it took. */
final readonly class SecondConnectionRun
{
    /** @param  list<string>  $statements  what it ran to completion, identifiers in double quotes */
    public function __construct(
        public mixed $result,
        public ?Throwable $error,
        public float $seconds,
        public array $statements,
    ) {}

    /** Whether it completed a statement matching $pattern. */
    public function ran(string $pattern): bool
    {
        foreach ($this->statements as $sql) {
            if (preg_match($pattern, $sql) === 1) {
                return true;
            }
        }

        return false;
    }
}
