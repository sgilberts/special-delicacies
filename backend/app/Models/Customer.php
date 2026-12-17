<?php

namespace App\Models;

use App\Models\Concerns\HasPasskeys;
use App\Models\Concerns\HasTwoFactorAuthentication;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'phone', 'password', 'profile_photo_path', 'is_active'])]
#[Hidden(['password', 'remember_token'])]
class Customer extends Authenticatable
{
    use HasApiTokens, HasFactory, HasPasskeys, HasTwoFactorAuthentication;

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'password' => 'hashed',
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            // Not fillable: only the archive/restore lifecycle writes this.
            'archived_at' => 'datetime',
        ];
    }

    /**
     * An archived customer is retained with all financial and audit history but
     * is no longer treated as an active customer account.
     */
    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /**
     * Public URL of the customer's uploaded avatar. The updated-at value is part
     * of the URL so a replacement image is never served from a stale cache.
     */
    public function profilePhotoUrl(): ?string
    {
        if (! $this->profile_photo_path) {
            return null;
        }

        return asset('storage/'.$this->profile_photo_path).'?v='.($this->updated_at?->getTimestamp() ?? 0);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function paymentTransactions(): HasMany
    {
        return $this->hasMany(PaymentTransaction::class);
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(CustomerAddress::class);
    }

    public function organisationMemberships(): HasMany
    {
        return $this->hasMany(OrganisationMembership::class);
    }

    public function organisationInvitations(): HasMany
    {
        return $this->hasMany(OrganisationInvitation::class);
    }

    public function commercialDocuments(): HasMany
    {
        return $this->hasMany(CommercialDocument::class);
    }

    public function creditLedgerEntries(): HasMany
    {
        return $this->hasMany(CustomerCreditLedgerEntry::class);
    }

    // ---- Phase 20: CRM, loyalty and marketing ---------------------------

    public function categoryAssignments(): HasMany
    {
        return $this->hasMany(CustomerCategoryAssignment::class);
    }

    public function feedback(): HasMany
    {
        return $this->hasMany(CustomerFeedback::class);
    }

    public function internalNotes(): HasMany
    {
        return $this->hasMany(CustomerNote::class);
    }

    public function loyaltyAccount(): HasOne
    {
        return $this->hasOne(LoyaltyAccount::class);
    }

    public function marketingConsentEvents(): HasMany
    {
        return $this->hasMany(MarketingConsentEvent::class);
    }

    public function cateringRequests(): HasMany
    {
        return $this->hasMany(CateringRequest::class);
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }
}
