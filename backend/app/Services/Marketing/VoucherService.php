<?php

namespace App\Services\Marketing;

use App\Models\Customer;
use App\Models\Order;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherIssuance;
use App\Models\VoucherRedemption;
use App\Services\AuditService;
use App\Services\PaymentAllocationService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Vouchers (decision V3 — owner approved).
 *
 * A redemption is a record. `orders.total` is never rewritten and the amount the
 * payment gateway is asked for never changes: the recorded `discount_amount` is
 * an audit figure, not a hidden financial discount. If the configuration is ever
 * flipped to "apply to order total", this service refuses instead of quietly
 * breaking the approved rule.
 *
 * V1, V2, V4, V5, V6 and V7 are unresolved, so the restrictive defaults apply:
 * fixed amount only, no stacking, targeted issuance only, mandatory total limit,
 * restaurant orders only, no public promotion surface.
 */
class VoucherService
{
    public function __construct(private readonly AuditService $audit) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(array $input, User $actor, Request $request): Voucher
    {
        $values = $this->validated($input);

        $voucher = DB::transaction(function () use ($values, $actor, $request): Voucher {
            $voucher = Voucher::create($values + [
                'currency' => 'GHS',
                'eligibility' => Voucher::ELIGIBILITY_SPECIFIC_CUSTOMERS,
                'service_scope' => Voucher::SCOPE_ORDER,
                'is_active' => false,
                'created_by' => $actor->id,
            ]);

            $this->audit->log($actor, 'marketing.voucher.created', 'Created voucher '.$voucher->code.'.', $voucher, null, [
                'code' => $voucher->code,
                'discount_type' => $voucher->discount_type,
                'discount_value' => (string) $voucher->discount_value,
                'usage_limit_total' => $voucher->usage_limit_total,
            ], $request);

            return $voucher;
        });

        return $voucher;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function update(Voucher $voucher, array $input, User $actor, Request $request): Voucher
    {
        $values = $this->validated($input, $voucher);

        return DB::transaction(function () use ($voucher, $values, $actor, $request): Voucher {
            $before = array_intersect_key($voucher->getAttributes(), $values);
            $voucher->fill($values)->save();

            $this->audit->log($actor, 'marketing.voucher.updated', 'Updated voucher '.$voucher->code.'.', $voucher, $before, $values, $request);

            return $voucher->refresh();
        });
    }

    public function issue(Voucher $voucher, Customer $customer, User $actor, Request $request): VoucherIssuance
    {
        return DB::transaction(function () use ($voucher, $customer, $actor, $request): VoucherIssuance {
            $issuance = VoucherIssuance::firstOrCreate(
                ['voucher_id' => $voucher->id, 'customer_id' => $customer->id],
                ['issued_by' => $actor->id, 'source' => 'staff', 'issued_at' => now()],
            );

            if ($issuance->wasRecentlyCreated) {
                $this->audit->log($actor, 'marketing.voucher.issued', 'Issued voucher '.$voucher->code.' to customer '.$customer->name.'.', $voucher, null, ['customer_id' => $customer->id], $request);
            }

            return $issuance;
        });
    }

    /**
     * Record a redemption against an order.
     *
     * V3: this method records the redemption and returns it. It does not touch
     * `orders.total`, `orders.grand_total`, any invoice balance or any payment
     * transaction — the caller must not either.
     */
    public function redeem(Voucher $voucher, Customer $customer, Order $order, ?User $actor = null, ?Request $request = null): VoucherRedemption
    {
        if (config('marketing.vouchers.apply_to_order_total', false)) {
            throw new DomainException('Voucher redemption is refused: the approved rule (V3) does not allow a voucher to change the order total or the amount charged.');
        }

        if ((int) $order->customer_id !== (int) $customer->id) {
            throw ValidationException::withMessages(['order' => ['That order does not belong to this customer.']]);
        }

        if (! $voucher->is_active) {
            throw new DomainException('That voucher is not active.');
        }

        $now = now();
        if ($voucher->starts_at && $voucher->starts_at->isAfter($now)) {
            throw new DomainException('That voucher is not valid yet.');
        }
        if ($voucher->ends_at && $voucher->ends_at->isBefore($now)) {
            throw new DomainException('That voucher has expired.');
        }

        $issued = VoucherIssuance::query()
            ->where('voucher_id', $voucher->id)
            ->where('customer_id', $customer->id)
            ->exists();

        if (! $issued) {
            throw new DomainException('That voucher has not been issued to this customer.');
        }

        $subtotalMinor = PaymentAllocationService::toMinorUnits((string) $order->subtotal);

        if ($voucher->minimum_order_value !== null
            && $subtotalMinor < PaymentAllocationService::toMinorUnits((string) $voucher->minimum_order_value)) {
            throw new DomainException('The order does not meet the minimum value for this voucher.');
        }

        if (config('marketing.vouchers.allow_stacking', false) === false) {
            $other = VoucherRedemption::query()
                ->where('subject_type', 'order')->where('subject_id', $order->id)
                ->where('status', VoucherRedemption::STATUS_APPLIED)
                ->where('voucher_id', '!=', $voucher->id)
                ->exists();

            if ($other) {
                throw new DomainException('Only one voucher may be applied to an order.');
            }
        }

        $discountMinor = min(
            PaymentAllocationService::toMinorUnits((string) $voucher->discount_value),
            $subtotalMinor,
        );

        return DB::transaction(function () use ($voucher, $customer, $order, $actor, $discountMinor, $request): VoucherRedemption {
            $locked = Voucher::query()->lockForUpdate()->findOrFail($voucher->id);

            $alreadyRedeemed = VoucherRedemption::query()
                ->where('voucher_id', $locked->id)
                ->where('status', VoucherRedemption::STATUS_APPLIED)
                ->count();

            if ($locked->usage_limit_total !== null && $alreadyRedeemed >= $locked->usage_limit_total) {
                throw new DomainException('This voucher has reached its total usage limit.');
            }

            $perCustomer = $locked->usage_limit_per_customer ?? (int) config('marketing.vouchers.default_usage_limit_per_customer', 1);
            $customerRedemptions = VoucherRedemption::query()
                ->where('voucher_id', $locked->id)
                ->where('customer_id', $customer->id)
                ->where('status', VoucherRedemption::STATUS_APPLIED)
                ->count();

            if ($customerRedemptions >= $perCustomer) {
                throw new DomainException('This customer has reached the usage limit for this voucher.');
            }

            $existing = VoucherRedemption::query()
                ->where('voucher_id', $locked->id)
                ->where('subject_type', 'order')
                ->where('subject_id', $order->id)
                ->first();

            if ($existing) {
                throw new DomainException('This voucher has already been redeemed on that order.');
            }

            $redemption = VoucherRedemption::create([
                'voucher_id' => $locked->id,
                'customer_id' => $customer->id,
                'subject_type' => 'order',
                'subject_id' => $order->id,
                'discount_amount' => number_format($discountMinor / 100, 2, '.', ''),
                'currency' => $locked->currency,
                'status' => VoucherRedemption::STATUS_APPLIED,
                'idempotency_key' => 'voucher:'.$locked->id.':order:'.$order->id,
                'applied_at' => now(),
                'applied_by' => $actor?->id,
            ]);

            // The order's financial values are recorded here for the audit trail
            // and are deliberately not modified (V3).
            $this->audit->log($actor, 'marketing.voucher.redeemed', 'Recorded voucher '.$locked->code.' on order '.$order->order_number.'.', $locked, null, [
                'order_id' => $order->id,
                'order_total_unchanged' => (string) $order->total,
                'discount_amount' => (string) $redemption->discount_amount,
            ], $request);

            return $redemption;
        });
    }

    public function reverse(VoucherRedemption $redemption, User $actor, string $reason): VoucherRedemption
    {
        if ($redemption->status === VoucherRedemption::STATUS_REVERSED) {
            return $redemption;
        }

        if (trim($reason) === '') {
            throw new DomainException('A reversal reason is required.');
        }

        return DB::transaction(function () use ($redemption, $actor, $reason): VoucherRedemption {
            $redemption->forceFill([
                'status' => VoucherRedemption::STATUS_REVERSED,
                'reversed_at' => now(),
                'reversed_by' => $actor->id,
                'reversal_reason' => substr(trim($reason), 0, 500),
            ])->save();

            $this->audit->log($actor, 'marketing.voucher.reversed', 'Reversed voucher redemption #'.$redemption->id.'.', $redemption, null, ['reason' => $reason]);

            return $redemption->refresh();
        });
    }

    /** @return array<string, mixed> */
    public function present(Voucher $voucher): array
    {
        $applied = $voucher->redemptions()->where('status', VoucherRedemption::STATUS_APPLIED)->count();

        return [
            'id' => $voucher->id,
            'code' => $voucher->code,
            'name' => $voucher->name,
            'description' => $voucher->description,
            'discount_type' => $voucher->discount_type,
            'discount_value' => (string) $voucher->discount_value,
            'currency' => $voucher->currency,
            'minimum_order_value' => $voucher->minimum_order_value,
            'starts_at' => $voucher->starts_at,
            'ends_at' => $voucher->ends_at,
            'usage_limit_total' => $voucher->usage_limit_total,
            'usage_limit_per_customer' => $voucher->usage_limit_per_customer,
            'eligibility' => $voucher->eligibility,
            'service_scope' => $voucher->service_scope,
            'is_active' => (bool) $voucher->is_active,
            'issued_count' => $voucher->issuances()->count(),
            'redeemed_count' => $applied,
            'apply_to_order_total' => false,
            'created_at' => $voucher->created_at,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validated(array $input, ?Voucher $existing = null): array
    {
        $code = strtoupper(trim((string) ($input['code'] ?? $existing?->code ?? '')));
        if (! preg_match('/^[A-Z0-9-]{3,40}$/', $code)) {
            throw ValidationException::withMessages(['code' => ['A voucher code must be 3–40 characters: letters, numbers or dashes.']]);
        }

        $duplicate = Voucher::query()->where('code', $code)->when($existing, fn ($query) => $query->whereKeyNot($existing->id))->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['code' => ['Another voucher already uses that code.']]);
        }

        $type = (string) ($input['discount_type'] ?? $existing?->discount_type ?? Voucher::DISCOUNT_FIXED);
        if (! in_array($type, config('marketing.vouchers.allowed_discount_types', ['fixed']), true)) {
            throw ValidationException::withMessages(['discount_type' => ['That discount type is not approved. Only a fixed amount is allowed.']]);
        }

        $value = $input['discount_value'] ?? $existing?->discount_value;
        if ($value === null || ! is_numeric($value) || (float) $value <= 0) {
            throw ValidationException::withMessages(['discount_value' => ['The discount value must be greater than zero.']]);
        }

        $totalLimit = $input['usage_limit_total'] ?? $existing?->usage_limit_total;
        if ($totalLimit === null || (int) $totalLimit < 1) {
            throw ValidationException::withMessages(['usage_limit_total' => ['A total usage limit is required on every voucher.']]);
        }

        $startsAt = $input['starts_at'] ?? $existing?->starts_at;
        $endsAt = $input['ends_at'] ?? $existing?->ends_at;
        if ($startsAt && $endsAt && strtotime((string) $endsAt) <= strtotime((string) $startsAt)) {
            throw ValidationException::withMessages(['ends_at' => ['The end date must be after the start date.']]);
        }

        return [
            'code' => $code,
            'name' => trim((string) ($input['name'] ?? $existing?->name ?? $code)),
            'description' => isset($input['description']) ? substr(trim((string) $input['description']), 0, 255) : $existing?->description,
            'discount_type' => $type,
            'discount_value' => number_format((float) $value, 2, '.', ''),
            'minimum_order_value' => isset($input['minimum_order_value']) && $input['minimum_order_value'] !== null
                ? number_format((float) $input['minimum_order_value'], 2, '.', '') : $existing?->minimum_order_value,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'usage_limit_total' => (int) $totalLimit,
            'usage_limit_per_customer' => (int) ($input['usage_limit_per_customer'] ?? $existing?->usage_limit_per_customer ?? config('marketing.vouchers.default_usage_limit_per_customer', 1)),
            'is_active' => (bool) ($input['is_active'] ?? $existing?->is_active ?? false),
        ];
    }
}
