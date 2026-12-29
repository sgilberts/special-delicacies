<?php

namespace App\Services;

use App\Exceptions\PhoneAlreadyVerified;
use App\Exceptions\VerifiedPhoneProtected;
use App\Models\Customer;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * One phone number, one account.
 *
 * Numbers are compared by what they dial, not how they were typed, so
 * "024 123 4567" and "+233241234567" are the same number. The database's own
 * unique index only sees the text, so claims are serialised on a lock per
 * number: two simultaneous registrations cannot both take it in two formats.
 */
class PhoneOwnership
{
    public const OVERRIDE_PERMISSION = 'security.phone_override';

    /**
     * Run $work once $phone is confirmed free for this account type.
     *
     * @template T
     *
     * @param  class-string<Customer|User>  $model
     * @param  Closure(): T  $work
     * @return T
     *
     * @throws PhoneAlreadyVerified when another account has verified the number
     * @throws ValidationException when another account holds it unverified
     */
    public function claim(string $model, string $phone, ?int $exceptId, Closure $work): mixed
    {
        return Cache::lock('phone-claim:'.hash('sha256', $model.':'.$this->key($phone)), 10)
            ->block(5, function () use ($model, $phone, $exceptId, $work): mixed {
                $this->assertNotVerifiedElsewhere($model, $phone, $exceptId);
                if ($this->others($model, $phone, $exceptId)->exists()) {
                    throw ValidationException::withMessages(['phone' => ['The phone has already been taken.']]);
                }

                return $work();
            });
    }

    /**
     * Mark a number verified for one account, refusing it when another account
     * verified the same number first.
     *
     * @param  class-string<Customer|User>  $model
     */
    public function verify(string $model, string $phone, int $accountId, Closure $work): mixed
    {
        return Cache::lock('phone-claim:'.hash('sha256', $model.':'.$this->key($phone)), 10)
            ->block(5, function () use ($model, $phone, $accountId, $work): mixed {
                $this->assertNotVerifiedElsewhere($model, $phone, $accountId);

                return $work();
            });
    }

    /**
     * Whether staff may change this account's number. A verified number belongs
     * to its holder: replacing it takes a separate permission and a reason, and
     * the new number still starts unverified. No permission allows taking a
     * number that another account holds; claim() refuses that for everyone.
     *
     * @return bool true when this is an override, which the caller must audit
     */
    public function authorizeStaffChange(User $actor, Customer|User $account, ?string $phone, ?string $reason): bool
    {
        if ($account->phone_verified_at === null || GhanaPhoneNumber::sameNumber($phone, $account->phone) || $actor->is($account)) {
            return false;
        }
        if (! $actor->hasPermission(self::OVERRIDE_PERMISSION)) {
            throw VerifiedPhoneProtected::forbidden();
        }
        if (mb_strlen(trim((string) $reason)) < 5) {
            throw VerifiedPhoneProtected::reasonRequired();
        }

        return true;
    }

    /** @param  class-string<Customer|User>  $model */
    public function assertNotVerifiedElsewhere(string $model, string $phone, ?int $exceptId): void
    {
        if ($this->others($model, $phone, $exceptId)->whereNotNull('phone_verified_at')->exists()) {
            throw new PhoneAlreadyVerified;
        }
    }

    /** Accounts of one type whose stored number dials $phone. */
    public function matching(string $model, string $phone): Builder
    {
        $stored = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '(', ''), ')', ''), '.', '')";
        try {
            $number = GhanaPhoneNumber::normalize($phone);

            // Older rows may hold the number as dialled from abroad, "00233…".
            return $model::query()->whereRaw("$stored IN (?, ?, ?, ?)", [...GhanaPhoneNumber::lookupVariants($number), '00'.substr($number, 1)]);
        } catch (ValidationException) {
            // Registration also accepts non-Ghanaian numbers.
            return $model::query()->whereRaw("$stored = ?", [$this->key($phone)]);
        }
    }

    private function others(string $model, string $phone, ?int $exceptId): Builder
    {
        return $this->matching($model, $phone)->when($exceptId !== null, fn (Builder $query) => $query->whereKeyNot($exceptId));
    }

    private function key(string $phone): string
    {
        try {
            return GhanaPhoneNumber::normalize($phone);
        } catch (ValidationException) {
            return str_replace([' ', '-', '(', ')', '.'], '', $phone);
        }
    }
}
