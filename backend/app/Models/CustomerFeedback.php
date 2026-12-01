<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Internal customer feedback (C2 owner approved: authenticated customers only,
 * for internal use, never published).
 */
#[Fillable([
    'customer_id', 'organisation_id', 'order_id', 'catering_request_id', 'reservation_id',
    'rating', 'comment', 'status', 'source', 'submitted_at',
    'moderated_by', 'moderated_at', 'moderation_note',
    'response_body', 'responded_by', 'responded_at',
])]
class CustomerFeedback extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_HIDDEN = 'hidden';

    public const SOURCE_PORTAL = 'portal';
    public const SOURCE_STAFF = 'staff';

    protected function casts(): array
    {
        return [
            'rating' => 'integer',
            'submitted_at' => 'datetime',
            'moderated_at' => 'datetime',
            'responded_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function moderator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'moderated_by');
    }

    public function responder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responded_by');
    }
}
