<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 14 (P14.3) — dietary change history.
 *
 * Every dietary write records the actor, the subject (student, group or
 * school), the before/after values and whether an already-submitted order
 * carries instructions that this change does not alter.
 */
#[Fillable([
    'organisation_id', 'subject_type', 'subject_id', 'actor_customer_id',
    'actor_user_id', 'action', 'changed_fields', 'affects_submitted_orders',
])]
class SchoolDietaryChangeLog extends Model
{
    /** The design names this table in the singular (design §5.4). */
    protected $table = 'school_dietary_change_log';

    public const SUBJECT_STUDENT = 'student';
    public const SUBJECT_GROUP = 'group';
    public const SUBJECT_SCHOOL = 'school';

    public const ACTION_CREATED = 'created';
    public const ACTION_UPDATED = 'updated';
    public const ACTION_DEACTIVATED = 'deactivated';
    public const ACTION_REACTIVATED = 'reactivated';

    protected function casts(): array
    {
        return [
            'changed_fields' => 'array',
            'affects_submitted_orders' => 'boolean',
        ];
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    public function actorCustomer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'actor_customer_id');
    }

    public function actorUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
