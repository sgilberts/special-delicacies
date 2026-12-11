<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/** Verifies existing passwords across supported Laravel hash drivers during upgrades. */
class CompatiblePasswordHasher
{
    public function check(string $plainText, ?string $hashedValue): bool
    {
        if ($hashedValue === null || $hashedValue === '') {
            return false;
        }

        try {
            return Hash::check($plainText, $hashedValue);
        } catch (RuntimeException $exception) {
            if (! str_contains($exception->getMessage(), 'does not use the ')) {
                throw $exception;
            }

            // PHP verifies bcrypt, Argon and Argon2id hashes by their encoded
            // format. This lets an account survive a hash-driver change without
            // weakening password verification or accepting plaintext values.
            return password_verify($plainText, $hashedValue);
        }
    }

    /** Verify a model password and upgrade it to the active driver when needed. */
    public function checkAndRehash(Model $account, string $plainText): bool
    {
        $hashedValue = (string) $account->getAttribute('password');
        if (! $this->check($plainText, $hashedValue)) {
            return false;
        }

        try {
            $needsRehash = Hash::needsRehash($hashedValue);
        } catch (RuntimeException) {
            $needsRehash = true;
        }

        if ($needsRehash) {
            $account->forceFill(['password' => Hash::make($plainText)])->save();
        }

        return true;
    }
}
