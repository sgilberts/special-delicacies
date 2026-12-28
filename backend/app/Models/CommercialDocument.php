<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'document_number', 'document_type', 'related_document_id', 'status', 'customer_id', 'organisation_id', 'issue_date', 'expiry_date',
    'currency', 'subtotal', 'discount_amount', 'discount_description', 'tax_amount', 'total', 'notes', 'terms',
    'created_by', 'updated_by', 'issued_by', 'issued_at', 'accepted_at', 'declined_at', 'cancelled_at',
    'voided_at', 'void_reason', 'corporate_meal_order_id', 'corporate_revision',
    'school_meal_order_id', 'school_revision', 'reservation_id',
    'minimum_payment_percentage', 'minimum_payment_amount', 'non_refundable_notice', 'accepted_revision',
])]
class CommercialDocument extends Model
{
    public const TYPE_QUOTATION = 'quotation';
    public const TYPE_INVOICE = 'invoice';
    public const TYPE_CREDIT_NOTE = 'credit_note';

    public const STATUS_DRAFT = 'draft';
    public const STATUS_ISSUED = 'issued';
    public const STATUS_ACCEPTED = 'accepted';
    public const STATUS_DECLINED = 'declined';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_VOIDED = 'voided';

    protected function casts(): array
    {
        return [
            'issue_date' => 'date',
            'expiry_date' => 'date',
            'subtotal' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'total' => 'decimal:2',
            'minimum_payment_percentage' => 'decimal:2',
            'minimum_payment_amount' => 'decimal:2',
            'issued_at' => 'datetime',
            'accepted_at' => 'datetime',
            'declined_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo { return $this->belongsTo(Customer::class); }
    public function organisation(): BelongsTo { return $this->belongsTo(Organisation::class); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
    public function updater(): BelongsTo { return $this->belongsTo(User::class, 'updated_by'); }
    public function issuer(): BelongsTo { return $this->belongsTo(User::class, 'issued_by'); }
    public function relatedDocument(): BelongsTo { return $this->belongsTo(self::class, 'related_document_id'); }
    public function creditNotes(): HasMany { return $this->hasMany(self::class, 'related_document_id'); }
    public function lines(): HasMany { return $this->hasMany(CommercialDocumentLine::class)->orderBy('position'); }
    public function histories(): HasMany { return $this->hasMany(CommercialDocumentHistory::class)->orderBy('created_at')->orderBy('id'); }
    public function paymentSchedules(): HasMany { return $this->hasMany(CommercialDocumentPaymentSchedule::class)->orderBy('position')->orderBy('id'); }
    public function orders(): HasMany { return $this->hasMany(Order::class); }

    /** Invoice promoted from this quotation, if one was created. */
    public function promotedInvoice(): HasOne
    {
        return $this->hasOne(self::class, 'related_document_id')->where('document_type', self::TYPE_INVOICE);
    }

    /** Reservation this invoice was prepared for, if any. */
    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    /** Allocations that have not been reversed. */
    public function activeAllocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class)->whereDoesntHave('reversal');
    }

    /** Customer credit applied to this invoice; counts as settled money. */
    public function creditApplications(): HasMany
    {
        return $this->hasMany(CustomerCreditLedgerEntry::class)->where('entry_type', CustomerCreditLedgerEntry::TYPE_APPLICATION);
    }

    public function isReservationInvoice(): bool
    {
        return $this->document_type === self::TYPE_INVOICE && $this->reservation_id !== null;
    }
}
