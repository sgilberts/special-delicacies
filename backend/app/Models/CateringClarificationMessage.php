<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One message in the clarification conversation of a catering request.
 *
 * The original clarification the restaurant asked for stays on the request
 * itself; this model records the exchange around it so nothing is overwritten.
 */
#[Fillable([
    'catering_request_id', 'author_type', 'author_id', 'author_name', 'body', 'read_at',
])]
class CateringClarificationMessage extends Model
{
    public const AUTHOR_CUSTOMER = 'customer';
    public const AUTHOR_STAFF = 'staff';
    public const AUTHOR_SYSTEM = 'system';

    protected function casts(): array
    {
        return ['read_at' => 'datetime'];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(CateringRequest::class, 'catering_request_id');
    }
}
