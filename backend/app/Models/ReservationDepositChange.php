<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'reservation_id', 'old_percentage', 'new_percentage', 'old_price_total', 'new_price_total',
    'old_deposit_required', 'new_deposit_required', 'actor_user_id', 'reason',
])]
class ReservationDepositChange extends Model
{
    use \Illuminate\Database\Eloquent\Factories\HasFactory;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'old_percentage' => 'decimal:2',
            'new_percentage' => 'decimal:2',
            'old_price_total' => 'decimal:2',
            'new_price_total' => 'decimal:2',
            'old_deposit_required' => 'decimal:2',
            'new_deposit_required' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
