<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One recorded notification in a staff member's notification centre.
 *
 * The row describes a change that already happened in an authoritative business
 * record. It is never the source of truth for that record, and deleting the
 * notification leaves the order, reservation, invoice, payment, refund or
 * customer exactly as it was.
 */
#[Fillable([
    'user_id', 'customer_id', 'category', 'event', 'title', 'body', 'details', 'subject_type', 'subject_id',
    'subject_reference', 'action_path', 'action_label', 'read_at', 'dedupe_key',
])]
class StaffNotification extends Model
{
    public const CATEGORY_ORDER = 'order';
    public const CATEGORY_RESERVATION = 'reservation';
    public const CATEGORY_CATERING = 'catering';
    public const CATEGORY_CORPORATE = 'corporate';
    public const CATEGORY_SCHOOL = 'school';
    public const CATEGORY_DOCUMENT = 'document';
    public const CATEGORY_PAYMENT = 'payment';
    public const CATEGORY_REFUND = 'refund';
    public const CATEGORY_CUSTOMER = 'customer';
    public const CATEGORY_ORGANISATION = 'organisation';
    public const CATEGORY_SUPPORT = 'support';

    public const CATEGORIES = [
        self::CATEGORY_ORDER, self::CATEGORY_RESERVATION, self::CATEGORY_CATERING, self::CATEGORY_CORPORATE,
        self::CATEGORY_SCHOOL, self::CATEGORY_DOCUMENT, self::CATEGORY_PAYMENT, self::CATEGORY_REFUND,
        self::CATEGORY_CUSTOMER, self::CATEGORY_ORGANISATION, self::CATEGORY_SUPPORT,
    ];

    protected function casts(): array
    {
        return ['read_at' => 'datetime', 'details' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function scopeUnread(Builder $query): Builder
    {
        return $query->whereNull('read_at');
    }
}
