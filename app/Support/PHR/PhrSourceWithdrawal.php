<?php

namespace App\Support\PHR;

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

    /** Reason => the sentence. */
    public const array NOTES = [
        self::ENTERED_IN_ERROR => 'The source says this was entered in error.',
        self::CANCELED => 'The source says this test was canceled.',
        self::NOT_GIVEN => 'The source says this vaccine was not given.',
        self::DO_NOT_GIVE => 'The source says this medication should not be given.',
        self::NOT_A_LAB => 'The source does not list this as a lab result.',
    ];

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
