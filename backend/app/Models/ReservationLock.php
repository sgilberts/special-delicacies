<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A single row locked FOR UPDATE by every reservation write. MySQL has no
 * range-exclusion constraint, so this serialises availability checks with the
 * allocation insert inside one transaction.
 */
class ReservationLock extends Model
{
    protected $table = 'reservation_locks';

    protected $fillable = ['name'];
}
