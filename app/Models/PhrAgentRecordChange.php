<?php

namespace App\Models;

use App\Services\AgentApi\AgentRecordChangeRecorder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One record a connected app changed in one request (#468). Written by
 * {@see AgentRecordChangeRecorder} in the write's own transaction,
 * so a refused or failed write leaves none. It names what was touched, never what it says.
 *
 * @property int $id
 * @property int $patient_id
 * @property string $resource_type
 * @property int|null $record_id
 * @property string $action
 * @property string|null $related_resource_type
 * @property int|null $related_record_id
 * @property string $oauth_client_id
 * @property string|null $client_name
 * @property int|null $acting_user_id
 * @property string|null $version_before
 * @property string|null $version_after
 * @property string|null $request_id
 * @property Carbon|null $created_at
 */
class PhrAgentRecordChange extends Model
{
    public const string CREATED = 'created';

    public const string UPDATED = 'updated';

    public const string DELETED = 'deleted';

    public const string RESTORED = 'restored';

    public const string RETRACTED = 'retracted';

    public const string LINKED = 'linked';

    public const string UNLINKED = 'unlinked';

    /** A review decision: the record's review status, and nothing else, changed. */
    public const string REVIEWED = 'reviewed';

    /** An import proposal accepted (its records arrive as rows of their own) or rejected. */
    public const string IMPORT_ACCEPTED = 'import_accepted';

    public const string IMPORT_REJECTED = 'import_rejected';

    /** @var list<string> */
    public const array ACTIONS = [
        self::CREATED,
        self::UPDATED,
        self::DELETED,
        self::RESTORED,
        self::RETRACTED,
        self::LINKED,
        self::UNLINKED,
        self::REVIEWED,
        self::IMPORT_ACCEPTED,
        self::IMPORT_REJECTED,
    ];

    public $timestamps = false;

    protected $table = 'phr_agent_record_changes';

    protected $fillable = [
        'patient_id',
        'resource_type',
        'record_id',
        'action',
        'related_resource_type',
        'related_record_id',
        'oauth_client_id',
        'client_name',
        'acting_user_id',
        'version_before',
        'version_after',
        'request_id',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'patient_id' => 'integer',
            'record_id' => 'integer',
            'related_record_id' => 'integer',
            'acting_user_id' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function actingUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acting_user_id');
    }
}
