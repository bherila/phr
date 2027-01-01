<?php

namespace App\Support\PHR;

use Carbon\CarbonImmutable;

/**
 * Why a source's entry is not a fact PHR records, and what a record says that an earlier
 * import made of one. The sentence starts the record's notes (a medication, which has
 * none, carries it in review_flags; a visit and a document carry the status
 * entered-in-error instead), and the review queue shows it as a flag.
 */
final class PhrSourceWithdrawal
{
    public const string ENTERED_IN_ERROR = 'entered_in_error';

    public const string CANCELED = 'canceled';

    public const string NOT_GIVEN = 'not_given';

    public const string DO_NOT_GIVE = 'do_not_give';

    public const string NOT_A_LAB = 'not_a_lab';

    public const string REQUEST_ERROR = 'request_entered_in_error';

    public const string REQUEST_PROHIBITED = 'request_do_not_give';

    /** Reason => the sentence. */
    public const array NOTES = [
        self::ENTERED_IN_ERROR => 'The source says this was entered in error.',
        self::CANCELED => 'The source says this test was canceled.',
        self::NOT_GIVEN => 'The source says this vaccine was not given.',
        self::DO_NOT_GIVE => 'The source says this medication should not be given.',
        self::REQUEST_ERROR => 'The source marked the paired medication request as entered in error. Review the details it supplied.',
        self::REQUEST_PROHIBITED => 'The source now marks the paired medication request as do not give. Review the details it supplied.',
        self::NOT_A_LAB => 'The source does not list this as a lab result.',
    ];

    /** The sentence, with when the source last changed its entry, where it says. */
    public static function note(string $reason, ?CarbonImmutable $at): string
    {
        return self::NOTES[$reason].($at === null ? '' : ' Dated '.$at->utc()->format('Y-m-d H:i:s').' UTC.');
    }

    /** When a source last changed an entry (FHIR's meta.lastUpdated), where it says so exactly. */
    public static function moment(mixed $lastUpdated): ?CarbonImmutable
    {
        if (! is_string($lastUpdated) || preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(\.\d+)?(Z|[+-]\d\d:\d\d)$/', $lastUpdated) !== 1) {
            return null;
        }
        try {
            return CarbonImmutable::parse($lastUpdated);
        } catch (\Throwable) {
            return null;
        }
    }

    private static function pattern(string $sentence): string
    {
        return '/'.preg_quote($sentence, '/').'(?: Dated (\d{4}-\d\d-\d\d \d\d:\d\d:\d\d) UTC\.)?/';
    }

    /** Retain the latest known source time, including a first date for an undated withdrawal. */
    public static function annotate(string $notes, string $reason, ?CarbonImmutable $at): string
    {
        $pattern = self::pattern(self::NOTES[$reason]);
        if (preg_match($pattern, $notes, $match) !== 1) {
            return trim(self::note($reason, $at)."\n".$notes);
        }
        if ($at === null || (isset($match[1]) && $at->utc()->toDateTimeString() <= $match[1])) {
            return $notes;
        }

        return (string) preg_replace($pattern, self::note($reason, $at), $notes, 1);
    }

    /** The withdrawal reason alone, used to distinguish date-only changes from new decisions. */
    public static function withoutDates(string $notes): string
    {
        foreach (self::NOTES as $sentence) {
            $notes = (string) preg_replace(self::pattern($sentence), $sentence, $notes);
        }

        return $notes;
    }

    /**
     * Whether a withdrawal these notes record still holds against an entry that states the
     * record again: it does unless the entry is known to be the later of the two, so an older
     * file read again undoes nothing. That an entry was not a lab is PHR's reading, not the
     * source's word, and holds against none.
     */
    public static function stands(string $notes, ?CarbonImmutable $restated, ?CarbonImmutable $requestTime = null): bool
    {
        foreach (array_diff_key(self::NOTES, [self::NOT_A_LAB => true]) as $reason => $note) {
            if (! str_contains($notes, $note)) {
                continue;
            }
            $dated = preg_match(self::pattern($note), $notes, $m) === 1 && isset($m[1]) ? CarbonImmutable::parse($m[1], 'UTC') : null;
            $time = in_array($reason, [self::REQUEST_ERROR, self::REQUEST_PROHIBITED], true) ? $requestTime : $restated;
            if ($dated === null || $time === null || $time->startOfSecond()->lessThanOrEqualTo($dated)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The flags a record's notes carry, for a person reviewing it.
     *
     * @return list<array{code: string, message: string}>
     */
    public static function flags(mixed $notes): array
    {
        $flags = [];
        foreach (is_string($notes) ? self::NOTES : [] as $code => $note) {
            if (str_contains($notes, $note)) {
                $flags[] = ['code' => $code, 'message' => $note];
            }
        }

        return $flags;
    }
}
