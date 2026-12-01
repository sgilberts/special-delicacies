<?php

namespace App\Services;

use App\Models\CommercialDocument;
use App\Models\Customer;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use DomainException;
use Illuminate\Database\Eloquent\Builder;

/**
 * DEC-03 — organisation-to-order linking.
 *
 * Every organisation association on an order is resolved here, on the server,
 * from the authenticated customer's active membership and organisation
 * permission. A client-supplied organisation identifier is never trusted.
 */
class OrganisationOrderService
{
    public const PERMISSION_VIEW = 'orders.view';
    public const PERMISSION_PLACE = 'orders.place';

    public function __construct(private readonly OrganisationAuthorization $authorization) {}

    /**
     * Resolve and authorise the organisation an order is placed for.
     *
     * @throws DomainException when the customer may not order for the organisation
     */
    public function resolveForOrder(?int $organisationId, ?int $customerId): ?Organisation
    {
        if ($organisationId === null) {
            return null;
        }

        if ($customerId === null) {
            throw new DomainException('Sign in with your customer account to place an organisation order.');
        }

        $customer = Customer::query()->whereKey($customerId)->where('is_active', true)->first();
        $organisation = Organisation::query()->find($organisationId);

        // Do not disclose whether an inaccessible organisation exists.
        if (! $customer || ! $organisation || ! $this->authorization->membership($customer, $organisation)) {
            throw new DomainException('Select an organisation you are an active member of.');
        }

        if (! $this->authorization->allows($customer, $organisation, self::PERMISSION_PLACE)) {
            throw new DomainException('You do not have permission to place orders for this organisation.');
        }

        return $organisation;
    }

    /**
     * Validate an optional order-to-commercial-document link. The document must
     * belong to the same customer (personal orders) or the same organisation.
     *
     * @throws DomainException
     */
    public function resolveDocument(?int $documentId, ?int $customerId, ?int $organisationId): ?CommercialDocument
    {
        if ($documentId === null) {
            return null;
        }

        if ($customerId === null) {
            throw new DomainException('A linked commercial document requires a signed-in customer account.');
        }

        $document = CommercialDocument::query()->find($documentId);
        if (! $document || in_array($document->status, [
            CommercialDocument::STATUS_DRAFT,
            CommercialDocument::STATUS_CANCELLED,
            CommercialDocument::STATUS_VOIDED,
        ], true)) {
            throw new DomainException('The selected commercial document cannot be linked to this order.');
        }

        if ($organisationId !== null) {
            if ((int) $document->organisation_id !== $organisationId) {
                throw new DomainException('The commercial document belongs to a different organisation.');
            }
            return $document;
        }

        if ($document->organisation_id !== null || (int) $document->customer_id !== $customerId) {
            throw new DomainException('The commercial document does not belong to this customer.');
        }

        return $document;
    }

    /**
     * Restrict an order query to what the customer may read: their own orders
     * plus orders owned by organisations where they hold the orders.view
     * permission. Orders placed for another member stay inside that organisation.
     */
    public function applyCustomerVisibility(Builder $query, Customer $customer): Builder
    {
        $organisationIds = $this->viewableOrganisationIds($customer);

        return $query->where(function (Builder $scope) use ($customer, $organisationIds): void {
            $scope->where('customer_id', $customer->id);
            if ($organisationIds !== []) {
                $scope->orWhereIn('organisation_id', $organisationIds);
            }
        });
    }

    /** @return array<int, int> */
    public function viewableOrganisationIds(Customer $customer): array
    {
        if (! $customer->is_active) {
            return [];
        }

        return $customer->organisationMemberships()
            ->where('status', OrganisationMembership::STATUS_ACTIVE)
            ->with('organisation')
            ->get()
            ->filter(fn (OrganisationMembership $membership) => $membership->organisation
                && $this->authorization->allows($customer, $membership->organisation, self::PERMISSION_VIEW))
            ->pluck('organisation_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }
}
