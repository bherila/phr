<?php

namespace App\Services\PHR\Goals;

use App\Models\PhrGoal;
use Illuminate\Validation\ValidationException;

/** The target a person asked for, as a goal of that measurement stores it. */
final class PhrGoalTarget
{
    /**
     * The numbers the direction needs, and no others. A blood pressure is two numbers to stay
     * under; both are needed.
     *
     * @param  array<string, mixed>  $input  validated: direction, target_low, target_high, target_secondary
     * @return array{direction: string, target_low: float|null, target_high: float|null, target_secondary: float|null}
     */
    public static function of(string $measure, array $input): array
    {
        $direction = (string) ($input['direction'] ?? '');
        [$low, $high, $second] = array_map(
            // To the places the columns keep, so what is checked here is what is stored.
            static fn (string $key): ?float => isset($input[$key]) ? round((float) $input[$key], 6) : null,
            ['target_low', 'target_high', 'target_secondary'],
        );
        if ($measure === PhrGoal::BLOOD_PRESSURE) {
            self::require($direction === PhrGoal::UNDER, 'direction', 'A blood pressure goal is a pair of numbers to stay under.');
            self::require($high !== null, 'target_high', 'Enter the top number to stay under.');
            self::require($second !== null, 'target_secondary', 'Enter the bottom number to stay under.');
            self::require($second < $high, 'target_secondary', 'The bottom number is lower than the top one.');

            return ['direction' => $direction, 'target_low' => null, 'target_high' => $high, 'target_secondary' => $second];
        }
        $usesLow = $direction !== PhrGoal::UNDER;
        $usesHigh = $direction !== PhrGoal::OVER;
        self::require(! $usesLow || $low !== null, 'target_low', $usesHigh ? 'Enter the lower number.' : 'Enter a target.');
        self::require(! $usesHigh || $high !== null, 'target_high', $usesLow ? 'Enter the higher number.' : 'Enter a target.');
        self::require(! $usesLow || ! $usesHigh || $low < $high, 'target_high', 'The higher number comes second.');

        return ['direction' => $direction, 'target_low' => $usesLow ? $low : null, 'target_high' => $usesHigh ? $high : null, 'target_secondary' => null];
    }

    /** @throws ValidationException */
    private static function require(bool $met, string $field, string $message): void
    {
        if (! $met) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }
}
