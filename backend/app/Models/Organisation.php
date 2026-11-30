<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['reference', 'owner_customer_id', 'name', 'type', 'description', 'business_email', 'business_phone', 'address', 'status'])]
class Organisation extends Model
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_SUSPENDED = 'suspended';

    public const TYPE_CORPORATE = 'corporate';
    public const TYPE_SCHOOL = 'school';

    /** The only classifications an organisation may hold. */
    public const TYPES = [self::TYPE_CORPORATE, self::TYPE_SCHOOL];

    /** Existing organisations are corporate until an owner reclassifies them. */
    protected $attributes = ['type' => self::TYPE_CORPORATE];

    public function owner(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'owner_customer_id');
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(OrganisationMembership::class);
    }

    public function creditLedgerEntries(): HasMany
    {
        return $this->hasMany(CustomerCreditLedgerEntry::class);
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(OrganisationInvitation::class);
    }

    public function commercialDocuments(): HasMany
    {
        return $this->hasMany(CommercialDocument::class);
    }
}
