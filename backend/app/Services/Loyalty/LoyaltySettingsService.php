<?php

namespace App\Services\Loyalty;

use App\Models\AdminAuditLog;
use App\Models\LoyaltyProgrammeSetting;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Loyalty programme configuration (decision L2 — owner approved).
 *
 * The active earning rate lives in `loyalty_programme_settings`, never in a
 * controller or a component, and never in the caller's request when points are
 * awarded. A change is validated, audited and prospective: existing ledger
 * entries keep the rate they were calculated with and are never recalculated.
 */
class LoyaltySettingsService
{
    public function __construct(private readonly AuditService $audit) {}

    public function current(): LoyaltyProgrammeSetting
    {
        $settings = LoyaltyProgrammeSetting::query()->orderBy('id')->first();

        if ($settings) {
            return $settings;
        }

        return LoyaltyProgrammeSetting::create([
            'is_enabled' => (bool) config('loyalty.enabled', true),
            'currency' => (string) config('loyalty.currency', 'GHS'),
            'earning_basis' => (string) config('loyalty.earning.basis', 'verified_receipt'),
            'points_per_unit' => (string) config('loyalty.earning.points_per_unit', 10),
            'rounding_mode' => (string) config('loyalty.earning.rounding', 'floor'),
            'minimum_qualifying_amount' => config('loyalty.earning.minimum_qualifying_amount'),
            'maximum_points_per_source' => config('loyalty.earning.maximum_points_per_source'),
            'award_trigger' => 'payment_verified',
            'expiry_months' => config('loyalty.expiry.months'),
            'include_delivery_fee' => (bool) config('loyalty.earning.include_delivery_fee', false),
        ]);
    }

    public function awardingEnabled(): bool
    {
        if (! config('loyalty.enabled', true)) {
            return false;
        }

        return (bool) $this->current()->is_enabled;
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        $settings = $this->current();

        return [
            'is_enabled' => (bool) $settings->is_enabled,
            'currency' => $settings->currency,
            'earning_basis' => $settings->earning_basis,
            'points_per_unit' => (string) $settings->points_per_unit,
            'rounding_mode' => $settings->rounding_mode,
            'award_trigger' => $settings->award_trigger,
            'include_delivery_fee' => (bool) $settings->include_delivery_fee,
            'expiry_months' => $settings->expiry_months,
            'minimum_qualifying_amount' => $settings->minimum_qualifying_amount,
            'maximum_points_per_source' => $settings->maximum_points_per_source,
            'earning_scope' => config('loyalty.earning.scope', ['order']),
            'redemption_enabled' => (bool) config('loyalty.redemption.enabled', false),
            'rewards_available' => false,
            'updated_at' => $settings->updated_at,
            'updated_by' => $settings->updater?->name,
            'history' => $this->history(),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function update(array $input, User $actor, Request $request): LoyaltyProgrammeSetting
    {
        $settings = $this->current();

        $values = [];
        if (array_key_exists('is_enabled', $input)) {
            $values['is_enabled'] = (bool) $input['is_enabled'];
        }
        if (array_key_exists('points_per_unit', $input)) {
            $rate = $input['points_per_unit'];
            if (! is_numeric($rate) || (float) $rate < 0 || (float) $rate > 1000) {
                throw ValidationException::withMessages(['points_per_unit' => ['The earning rate must be a number between 0 and 1000 points per unit of currency.']]);
            }
            $values['points_per_unit'] = number_format((float) $rate, 4, '.', '');
        }
        if (array_key_exists('include_delivery_fee', $input)) {
            $values['include_delivery_fee'] = (bool) $input['include_delivery_fee'];
        }

        // The earning basis is approved (L2) and is not changeable from a
        // request: switching it would silently change what every award means.
        if (array_key_exists('earning_basis', $input) && (string) $input['earning_basis'] !== $settings->earning_basis) {
            throw ValidationException::withMessages(['earning_basis' => ['The earning basis is fixed by the approved loyalty rule and cannot be changed here.']]);
        }

        if ($values === []) {
            return $settings;
        }

        return DB::transaction(function () use ($settings, $values, $actor, $request): LoyaltyProgrammeSetting {
            $locked = LoyaltyProgrammeSetting::query()->lockForUpdate()->findOrFail($settings->id);
            $old = [];
            $new = [];

            foreach ($values as $key => $value) {
                $before = $key === 'points_per_unit' ? (string) $locked->{$key} : $locked->{$key};
                if ((string) $before === (string) $value) {
                    continue;
                }
                $old[$key] = $before;
                $new[$key] = $value;
            }

            if ($new === []) {
                return $locked;
            }

            $locked->forceFill($new + ['updated_by' => $actor->id])->save();

            // Rate history: the audit trail records the previous and new values
            // so a later reader can see when the rate changed and who changed it.
            $this->audit->log(
                $actor,
                'loyalty.settings.updated',
                'Updated the loyalty programme configuration.',
                $locked,
                $old,
                $new,
                $request,
            );

            return $locked->refresh();
        });
    }

    /** @return list<array<string, mixed>> */
    private function history(): array
    {
        return AdminAuditLog::query()
            ->with('user:id,name')
            ->where('action', 'loyalty.settings.updated')
            ->latest('created_at')->latest('id')->limit(10)->get()
            ->map(fn (AdminAuditLog $log) => [
                'changed_at' => $log->created_at,
                'changed_by' => $log->user?->name,
                'previous' => $log->old_values,
                'new' => $log->new_values,
            ])->all();
    }
}
