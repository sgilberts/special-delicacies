<?php

namespace App\Services;

use App\Models\CommercialDocument;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Phase 16 — customer delivery of issued commercial documents.
 *
 * Uses the application's existing mail configuration only (no new provider).
 * The sandbox and the test harness run `MAIL_MAILER=log`/`array`, so a
 * notification is written to the log rather than delivered to a real inbox;
 * the completion report states which transport was used.
 *
 * A document is never altered by a delivery attempt: failures are logged and
 * the issuing transaction is unaffected. Internal notes are never sent, and a
 * document without a customer e-mail address produces no notification at all.
 */
class CommercialDocumentNotifier
{
    public const LABELS = [
        CommercialDocument::TYPE_QUOTATION => 'Quotation',
        CommercialDocument::TYPE_INVOICE => 'Invoice',
    ];

    /** Notify the customer that a document has been issued. Returns whether a message was handed to the mailer. */
    public function issued(CommercialDocument $document): bool
    {
        // Phase 18: record the issue in the customer's notification centre and
        // communication history before attempting the existing e-mail.
        app(LifecycleNotifier::class)->documentIssued($document);

        $email = $document->customer?->email;
        if (! $email) {
            return false;
        }

        $brandName = app(MailBranding::class)->data()['name'];
        $label = self::LABELS[$document->document_type] ?? 'Document';
        $subject = sprintf('%s — %s %s', $brandName, $label, $document->document_number);
        $body = implode("\n", array_filter([
            'Hello '.($document->customer?->name ?? 'there').',',
            '',
            sprintf('Your %s %s has been issued.', strtolower($label), $document->document_number),
            'Amount: '.$document->currency.' '.$document->total,
            $document->issue_date ? 'Issued: '.$document->issue_date->toDateString() : null,
            $document->expiry_date ? 'Valid until: '.$document->expiry_date->toDateString() : null,
            $document->terms ? 'Terms: '.$document->terms : null,
            '',
            'You can view, print and accept it from your account under Quotations and invoices.',
            '',
            $brandName,
        ]));

        try {
            Mail::raw($body, function ($message) use ($email, $subject): void {
                $message->to($email)->subject($subject);
            });

            return true;
        } catch (Throwable $exception) {
            Log::warning('Commercial document notification could not be sent.', [
                'document' => $document->document_number,
                'type' => $document->document_type,
                'error' => $exception->getMessage(),
            ]);

            return false;
        }
    }
}
