<?php

namespace App\Services\PHR\Records;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A restore that would break a rule a standing record already relies on (#468), refused
 * with why. Nothing changed. Callers answer it as a 409 carrying the reason.
 */
final class RecordRestoreRefused extends ConflictHttpException
{
    /** A standing health log of the patient now has this log's name. */
    public const string NAME_RESERVED = 'name_reserved';

    /** Another standing record of the patient now holds this record's import identity. */
    public const string EXTERNAL_ID_TAKEN = 'external_id_taken';

    /** A standing document of the patient, from the same source, has the same file. */
    public const string DUPLICATE_FILE = 'duplicate_file';

    /** The entry's health log is deleted: restore the log, which brings back the entries deleted with it. */
    public const string PARENT_DELETED = 'parent_deleted';

    /**
     * Deleted longer ago than PHR_DELETED_RECORD_RETENTION_DAYS (#469): removed for good, or
     * due and about to be. Neither comes back.
     */
    public const string PURGED = 'purged';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
