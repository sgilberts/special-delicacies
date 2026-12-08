<?php

namespace App\Events;

use App\Models\CommercialDocument;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * One commercial document's financial position changed.
 *
 * Staff screens on the existing `financials` private channel receive the single
 * affected document so they can update that row in place instead of reloading
 * the register. Authorisation is the channel's own RBAC rule
 * (financials.view), so a staff member without financial access never receives
 * it.
 */
class FinancialDocumentUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /** @param array{payment_state: string, settled_amount: string, outstanding_balance: string} $balance */
    public function __construct(public CommercialDocument $document, public array $balance) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('financials')];
    }

    public function broadcastAs(): string
    {
        return 'document.updated';
    }

    public function broadcastWith(): array
    {
        return ['document' => [
            'id' => $this->document->id,
            'document_number' => $this->document->document_number,
            'document_type' => $this->document->document_type,
            'status' => $this->document->status,
            'total' => (string) $this->document->total,
            'currency' => $this->document->currency,
            'customer_id' => $this->document->customer_id,
            'organisation_id' => $this->document->organisation_id,
            'payment_state' => $this->balance['payment_state'] ?? 'unpaid',
            'settled_amount' => $this->balance['settled_amount'] ?? '0.00',
            'outstanding_balance' => $this->balance['outstanding_balance'] ?? (string) $this->document->total,
            'updated_at' => $this->document->updated_at?->toISOString(),
        ]];
    }
}
