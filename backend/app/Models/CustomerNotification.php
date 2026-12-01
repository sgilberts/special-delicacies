<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 18 — one recorded communication in the customer's notification centre.
 *
 * The row is the customer-visible record of something that actually happened in
 * an authoritative business record (order, reservation, quotation, invoice,
 * catering request, programme order). It is never the source of truth for the
 * business state and nothing in the tracking layer mutates that state.
 */
#[Fillable([
    'customer_id', 'organisation_id', 'recipient_type', 'recipient_email', 'recipient_phone',
    'category', 'event', 'title', 'body', 'subject_type', 'subject_id', 'subject_reference',
    'action_path', 'channels', 'read_at', 'dedupe_key',
])]
class CustomerNotification extends Model
{
    public const RECIPIENT_CUSTOMER = 'customer';
    public const RECIPIENT_GUEST = 'guest';

    public const CATEGORY_ORDER = 'order';
    public const CATEGORY_CATERING = 'catering';
    public const CATEGORY_CORPORATE = 'corporate';
    public const CATEGORY_SCHOOL = 'school';
    public const CATEGORY_RESERVATION = 'reservation';
    public const CATEGORY_DOCUMENT = 'document';
    public const CATEGORY_PAYMENT = 'payment';
    public const CATEGORY_PRODUCTION = 'production';

    public const CATEGORIES = [
        self::CATEGORY_ORDER, self::CATEGORY_CATERING, self::CATEGORY_CORPORATE, self::CATEGORY_SCHOOL,
        self::CATEGORY_RESERVATION, self::CATEGORY_DOCUMENT, self::CATEGORY_PAYMENT, self::CATEGORY_PRODUCTION,
    ];

    protected function casts(): array
    {
        return [
            'channels' => 'array',
            'read_at' => 'datetime',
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

    public function deliveries(): HasMany
    {
        return $this->hasMany(NotificationDelivery::class);
    }

    public function scopeUnread(Builder $query): Builder
    {
        return $query->whereNull('read_at');
    }

    /** Account inbox: only records addressed to a customer account. */
    public function scopeForInbox(Builder $query): Builder
    {
        return $query->where('recipient_type', self::RECIPIENT_CUSTOMER);
    }
}
