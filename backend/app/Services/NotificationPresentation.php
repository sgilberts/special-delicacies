<?php

namespace App\Services;

use App\Models\CateringRequest;
use App\Models\ChatConversation;
use App\Models\CommercialDocument;
use App\Models\CorporateMealOrder;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Organisation;
use App\Models\PaymentTransaction;
use App\Models\RefundRequest;
use App\Models\Reservation;
use App\Models\SchoolMealOrder;
use Illuminate\Database\Eloquent\Model;

/**
 * Shared presentation rules for the staff and customer notification centres.
 *
 * Only an allow-listed set of business records can be resolved, and the status
 * returned is read from that record — never invented. Deleting a notification
 * does not change anything here: the record keeps its own lifecycle.
 */
class NotificationPresentation
{
    /** Category labels shared by both notification centres. */
    public const CATEGORY_LABELS = [
        'order' => 'Order',
        'reservation' => 'Reservation',
        'catering' => 'Catering',
        'corporate' => 'Corporate meals',
        'school' => 'School meals',
        'document' => 'Quotation & invoice',
        'payment' => 'Payment',
        'production' => 'Production',
        'refund' => 'Refund',
        'customer' => 'Customer',
        'organisation' => 'Organisation',
        'support' => 'Support conversation',
    ];

    /** The allow-listed subject classes a notification may point at. */
    private const SUBJECTS = [
        Order::class,
        Reservation::class,
        CateringRequest::class,
        CorporateMealOrder::class,
        SchoolMealOrder::class,
        CommercialDocument::class,
        PaymentTransaction::class,
        RefundRequest::class,
        Customer::class,
        Organisation::class,
        ChatConversation::class,
    ];

    public static function categoryLabel(?string $category): string
    {
        return self::CATEGORY_LABELS[(string) $category] ?? ucfirst(str_replace('_', ' ', (string) $category));
    }

    /**
     * The contextual action label. A stored label wins; otherwise it is derived
     * from the notification category and the record it points at.
     */
    public static function actionLabel(?string $stored, string $category, ?string $subjectType, ?int $subjectId, ?string $event = null): ?string
    {
        if ($stored) {
            return $stored;
        }

        if ($category === 'document') {
            $document = self::subject($subjectType, $subjectId);
            $isInvoice = $document instanceof CommercialDocument
                ? $document->document_type === CommercialDocument::TYPE_INVOICE
                : str_contains((string) $event, 'invoice');

            return $isInvoice ? 'View Invoice' : 'View Quotation';
        }

        return match ($category) {
            'order' => 'View Order',
            'reservation' => 'View Reservation',
            'catering' => 'View Catering Request',
            'corporate' => 'View Corporate Meal',
            'school' => 'View School Order',
            'payment' => 'View Receipt',
            'refund' => 'View Refund',
            'customer' => 'View Customer',
            'organisation' => 'View Organisation',
            'support' => 'View Conversation',
            default => null,
        };
    }

    /**
     * The in-app destination for a notification's contextual action.
     *
     * A stored path always wins. When it is missing, only the categories whose
     * destination is a stable, permission-checked record page get one: an
     * organisation notification opens the read-only staff organisation detail
     * rather than the organisation list, so the action lands on the exact
     * record the notification names.
     */
    public static function actionPath(?string $stored, string $category, ?string $subjectType, ?int $subjectId): ?string
    {
        if ($stored) {
            return $stored;
        }

        if ($category === 'organisation' && $subjectType === Organisation::class && $subjectId) {
            return '/admin/organisations/'.$subjectId;
        }

        return null;
    }

    /** Resolve the related business record, or null when it is not allow-listed or no longer exists. */
    public static function subject(?string $subjectType, ?int $subjectId): ?Model
    {
        if (! $subjectType || ! $subjectId || ! in_array($subjectType, self::SUBJECTS, true)) {
            return null;
        }

        return $subjectType::query()->find($subjectId);
    }

    /** Human name of the related record type, e.g. "Reservation". */
    public static function subjectLabel(?string $subjectType): ?string
    {
        if (! $subjectType) {
            return null;
        }

        return match ($subjectType) {
            Order::class => 'Order',
            Reservation::class => 'Reservation',
            CateringRequest::class => 'Catering request',
            CorporateMealOrder::class => 'Corporate meal order',
            SchoolMealOrder::class => 'School meal order',
            CommercialDocument::class => 'Commercial document',
            PaymentTransaction::class => 'Payment',
            RefundRequest::class => 'Refund request',
            Customer::class => 'Customer',
            Organisation::class => 'Organisation',
            ChatConversation::class => 'Support conversation',
            default => null,
        };
    }

    /** The current status of the related record, read from the record itself. */
    public static function subjectStatus(?string $subjectType, ?int $subjectId): ?string
    {
        $subject = self::subject($subjectType, $subjectId);

        if ($subject === null) {
            return null;
        }

        if ($subject instanceof Customer) {
            return $subject->is_active ? 'active' : 'inactive';
        }

        if ($subject instanceof CommercialDocument) {
            return $subject->status ? ucfirst(str_replace('_', ' ', (string) $subject->status)) : null;
        }

        $status = $subject->getAttribute('status');

        return $status ? ucfirst(str_replace('_', ' ', (string) $status)) : null;
    }

    /** When the described business event happened. */
    public static function eventAt(?string $subjectType, ?int $subjectId): ?string
    {
        $subject = self::subject($subjectType, $subjectId);

        if ($subject === null) {
            return null;
        }

        $at = $subject->getAttribute('updated_at') ?? $subject->getAttribute('created_at');

        return $at?->toIso8601String();
    }
}
