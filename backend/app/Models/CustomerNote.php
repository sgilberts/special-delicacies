<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An internal staff note about a customer. Never shown to the customer. */
#[Fillable(['customer_id', 'body', 'is_pinned', 'created_by'])]
class CustomerNote extends Model
{
    protected function casts(): array
    {
        return ['is_pinned' => 'boolean'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
