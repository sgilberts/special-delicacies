<?php

namespace App\Services\Inventory;

/**
 * Human-readable, collision-resistant document references.
 *
 * A random suffix is used instead of a sequential counter so two concurrent
 * requests cannot allocate the same reference; the unique index on every
 * reference column is the final guard.
 */
final class ReferenceGenerator
{
    public static function make(string $prefix): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $suffix = '';

        for ($i = 0; $i < 6; $i++) {
            $suffix .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return strtoupper($prefix).'-'.now()->format('Ymd').'-'.$suffix;
    }
}
