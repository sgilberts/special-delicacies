<?php

namespace App\Http\Controllers\Api\V1\Admin\Security;

use App\Http\Controllers\Concerns\SortsListings;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\User;
use App\Services\Security\SecurityPresenter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Shared helpers for the permission-controlled security-monitoring endpoints.
 */
abstract class SecurityAdminController extends Controller
{
    use SortsListings;

    protected function presenter(): SecurityPresenter
    {
        return app(SecurityPresenter::class);
    }

    /** Raw IP addresses are visible only to a staff member with the sensitive permission. */
    protected function canViewSensitive(Request $request): bool
    {
        $user = $request->user();

        return $user instanceof User
            && $user->hasPermission((string) config('login-security.sensitive_ip_permission', 'security.login_activity.view_sensitive'));
    }

    protected function perPage(Request $request, int $default = 25, int $max = 100): int
    {
        return min(max($request->integer('per_page', $default), 1), $max);
    }

    /**
     * Expose a `risk_rank` so risk sorts by severity (low to critical); the
     * stored level is text and would otherwise sort alphabetically.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<*>  $query
     */
    protected function selectRiskRank($query): void
    {
        $query->select($query->getModel()->qualifyColumn('*'))->selectRaw(
            "case risk_level when 'low' then 1 when 'medium' then 2 when 'high' then 3 when 'critical' then 4 else 0 end as risk_rank"
        );
    }

    /** @return array<string,mixed>|null */
    protected function accountPayload(?Model $account): ?array
    {
        if ($account === null) {
            return null;
        }

        return [
            'type' => $account instanceof Customer ? 'customer' : 'staff',
            'id' => $account->getKey(),
            'name' => (string) $account->getAttribute('name'),
            'email' => (string) ($account->getAttribute('email') ?? ''),
        ];
    }

    /**
     * Restrict a query to one audience when the request asks for it.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<*>  $query
     */
    protected function applyAudience($query, Request $request, string $typeColumn = 'authenticatable_type'): void
    {
        $type = $request->query('account_type');

        if ($type === 'customer') {
            $query->where($typeColumn, (new Customer)->getMorphClass());
        } elseif ($type === 'staff') {
            $query->where($typeColumn, (new User)->getMorphClass());
        }
    }
}
