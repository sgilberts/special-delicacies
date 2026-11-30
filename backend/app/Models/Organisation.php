<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['reference', 'owner_customer_id', 'name', 'type', 'description', 'business_email', 'business_phone', 'address', 'status', 'requires_order_approval'])]
class Organisation extends Model
{
    /** Phase 13: organisations opt in to internal corporate order approval. */
    protected function casts(): array
    {
        return [
            'requires_order_approval' => 'boolean',
            'approval_policy_updated_at' => 'datetime',
        ];
    }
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

    /** Phase 13: the staff member who last changed the approval policy. */
    public function approvalPolicyUpdatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approval_policy_updated_by');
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

    /** Phase 13: corporate weekly meal orders placed for this organisation. */
    public function corporateMealOrders(): HasMany
    {
        return $this->hasMany(CorporateMealOrder::class);
    }

    /** Phase 14 (P14.5): school weekly meal orders placed for this school. */
    public function schoolMealOrders(): HasMany
    {
        return $this->hasMany(SchoolMealOrder::class);
    }

    /** Phase 14: school-specific operational profile (schools only). */
    public function schoolProfile(): HasOne
    {
        return $this->hasOne(SchoolProfile::class);
    }

    /** Phase 14: the school's delivery points (schools only). */
    public function deliveryLocations(): HasMany
    {
        return $this->hasMany(SchoolDeliveryLocation::class);
    }

    /** Phase 14 (P14.3): meal groups, students and dietary records (schools only). */
    public function mealGroups(): HasMany
    {
        return $this->hasMany(SchoolMealGroup::class);
    }

    public function students(): HasMany
    {
        return $this->hasMany(SchoolStudent::class);
    }

    public function dietaryRequirements(): HasMany
    {
        return $this->hasMany(SchoolDietaryRequirement::class);
    }

    public function dietaryChangeLog(): HasMany
    {
        return $this->hasMany(SchoolDietaryChangeLog::class);
    }

    public function isSchool(): bool
    {
        return $this->type === self::TYPE_SCHOOL;
    }
}
