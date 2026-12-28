<?php

namespace App\Services\PHR\Goals;

use Carbon\CarbonImmutable;

/**
 * One reading a goal counts, or cannot: a lab result or a vital, in the goal's own unit.
 * `problem` says why it has no place on the goal's scale. A limit ("<5") has its number as
 * `value` and says so in `comparator`.
 */
final readonly class GoalReading
{
    /** Its unit is one that cannot be put in the goal's. */
    public const string OTHER_UNIT = 'other_unit';

    /** Its source gave no unit. */
    public const string NO_UNIT = 'no_unit';

    /** It is words, not a number. */
    public const string NOT_NUMERIC = 'not_numeric';

    /** A blood pressure without both its numbers. */
    public const string INCOMPLETE = 'incomplete';

    /**
     * @param  'lab'|'vital'  $type
     * @param  self::OTHER_UNIT|self::NO_UNIT|self::NOT_NUMERIC|self::INCOMPLETE|null  $problem
     * @param  float|null  $secondary  a blood pressure's lower number
     * @param  string|null  $written  the value as its source wrote it, for a reading with a problem
     * @param  CarbonImmutable|null  $recordedAt  when PHR first held it
     */
    public function __construct(
        public string $type,
        public int $id,
        public CarbonImmutable $at,
        public bool $dateOnly,
        public ?float $value,
        public ?float $secondary = null,
        public ?string $comparator = null,
        public ?string $problem = null,
        public ?string $written = null,
        public ?string $writtenUnit = null,
        public ?string $reviewStatus = null,
        public ?CarbonImmutable $recordedAt = null,
    ) {}

    public function day(): string
    {
        return $this->at->toDateString();
    }

    public function isMeasured(): bool
    {
        return $this->problem === null && $this->value !== null && $this->comparator === null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'id' => $this->id,
            'at' => $this->at->toDateTimeString(),
            'date_only' => $this->dateOnly,
            'value' => $this->value,
            'secondary' => $this->secondary,
            'comparator' => $this->comparator,
            'review_status' => $this->reviewStatus,
        ];
    }
}
