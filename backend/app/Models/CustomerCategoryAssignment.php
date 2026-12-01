<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['customer_id', 'customer_category_id', 'assigned_by', 'source', 'assigned_at'])]
class CustomerCategoryAssignment extends Model
{
    public const SOURCE_STAFF = 'staff';
    public const SOURCE_REGISTRATION = 'registration';
    public const SOURCE_MIGRATION = 'migration';

    protected function casts(): array
    {
        return ['assigned_at' => 'datetime'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(CustomerCategory::class, 'customer_category_id');
    }

    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }
}
