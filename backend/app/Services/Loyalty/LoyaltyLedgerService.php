<?php

namespace App\Services\Loyalty;

use App\Models\Customer;
use App\Models\LoyaltyAccount;
use App\Models\LoyaltyLedgerEntry;
use DomainException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * The append-only loyalty ledger.
 *
 * A ledger entry is never updated or deleted. The balance is maintained in the
 * same transaction as the entry that changed it, and the account row is locked
 * (`SELECT ... FOR UPDATE`) before a balance is read so two concurrent awards or
 * reversals cannot lose an update.
 */
class LoyaltyLedgerService
{
    public function accountFor(Customer $customer, bool $lock = false): LoyaltyAccount
    {
        $query = LoyaltyAccount::query()->where('customer_id', $customer->id);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first() ?? LoyaltyAccount::create([
            'customer_id' => $customer->id,
            'points_balance' => 0,
            'lifetime_earned' => 0,
            'lifetime_reversed' => 0,
            'lifetime_redeemed' => 0,
            'status' => LoyaltyAccount::STATUS_ACTIVE,
        ]);
    }

    public function entryFor(string $idempotencyKey): ?LoyaltyLedgerEntry
    {
        return LoyaltyLedgerEntry::query()->where('idempotency_key', $idempotencyKey)->first();
    }

    /**
     * Append one entry and move the balance. Must be called inside a database
     * transaction with the account row already locked.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function append(LoyaltyAccount $account, string $type, int $points, array $attributes = []): LoyaltyLedgerEntry
    {
        if ($points === 0) {
            throw new DomainException('A loyalty ledger entry must change the balance.');
        }

        $before = (int) $account->points_balance;
        $after = $before + $points;

        if ($after < 0) {
            throw new DomainException('The loyalty balance cannot go below zero.');
        }

        $entry = LoyaltyLedgerEntry::create(array_merge($attributes, [
            'loyalty_account_id' => $account->id,
            'entry_type' => $type,
            'points' => $points,
            'balance_before' => $before,
            'balance_after' => $after,
        ]));

        $account->forceFill([
            'points_balance' => $after,
            'lifetime_earned' => (int) $account->lifetime_earned + ($type === LoyaltyLedgerEntry::TYPE_EARN ? $points : 0),
            'lifetime_reversed' => (int) $account->lifetime_reversed + ($type === LoyaltyLedgerEntry::TYPE_REVERSE ? abs($points) : 0),
            'lifetime_redeemed' => (int) $account->lifetime_redeemed + ($type === LoyaltyLedgerEntry::TYPE_REDEEM ? abs($points) : 0),
        ])->save();

        return $entry;
    }

    /** @return array<string, mixed> */
    public function summary(Customer $customer): array
    {
        $account = LoyaltyAccount::query()->where('customer_id', $customer->id)->first();

        return [
            'enrolled' => $account !== null,
            'points_balance' => (int) ($account?->points_balance ?? 0),
            'lifetime_earned' => (int) ($account?->lifetime_earned ?? 0),
            'lifetime_reversed' => (int) ($account?->lifetime_reversed ?? 0),
            'lifetime_redeemed' => (int) ($account?->lifetime_redeemed ?? 0),
            'status' => $account?->status,
        ];
    }

    public function history(Customer $customer, int $perPage = 20): LengthAwarePaginator
    {
        $account = LoyaltyAccount::query()->where('customer_id', $customer->id)->first();

        if (! $account) {
            return LoyaltyLedgerEntry::query()->whereRaw('1 = 0')->paginate($perPage);
        }

        return LoyaltyLedgerEntry::query()
            ->where('loyalty_account_id', $account->id)
            ->latest('created_at')->latest('id')
            ->paginate(max(1, min($perPage, 100)))
            ->through(fn (LoyaltyLedgerEntry $entry) => [
                'id' => $entry->id,
                'entry_type' => $entry->entry_type,
                'points' => (int) $entry->points,
                'balance_after' => (int) $entry->balance_after,
                'eligible_amount' => $entry->eligible_amount,
                'currency' => $entry->currency,
                'earning_rate' => $entry->earning_rate,
                'source_type' => $entry->source_type,
                'source_id' => $entry->source_id,
                'source_reference' => $entry->calculation['receipt_reference'] ?? null,
                'reason' => $entry->reason,
                'created_at' => $entry->created_at,
            ]);
    }
}
