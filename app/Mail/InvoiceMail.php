<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\Company;
use App\Models\Invoice;
use App\Models\Quote;
use App\Services\Invoicing\InvoicePdf;
use App\Support\CurrentCompany;
use App\Support\Fx;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * An invoice or quote to a client, or a payment reminder (D170), with the PDF attached and the
 * payment link when there is one. Queued; the PDF is drawn when it's sent, so a reminder shows
 * what is owed then.
 */
final class InvoiceMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /** @param int|null $reminder days from the due date when this is a reminder (−3 = three days before) */
    public function __construct(public readonly Company $company, public readonly Invoice|Quote $document, public readonly ?int $reminder = null) {}

    public function envelope(): Envelope
    {
        $from = $this->company->legal_name ?? $this->company->name;
        $number = $this->document->number;

        return new Envelope(subject: match (true) {
            $this->document instanceof Quote => "Quote {$number} from {$from}",
            $this->reminder === null => "Invoice {$number} from {$from}",
            $this->reminder < 0 => "Reminder: invoice {$number} is due on ".$this->dueText(),
            $this->reminder === 0 => "Invoice {$number} is due today",
            default => "Overdue: invoice {$number} from {$from}",
        });
    }

    public function content(): Content
    {
        $document = $this->document;
        $invoice = $document instanceof Invoice ? $document : null;

        return new Content(markdown: 'mail.invoice', with: [
            'company' => $this->company->legal_name ?? $this->company->name,
            'client' => $document->client->contact_name ?? $document->client->billingName(),
            'kind' => $invoice === null ? 'quote' : ($this->reminder === null ? 'invoice' : 'reminder'),
            'number' => $document->number,
            'total' => $invoice !== null ? $invoice->money($invoice->isForeign() ? (int) $invoice->foreign_total_minor : $invoice->billedPaise())
                : Fx::format($document->currency->isHome() ? $document->total_paise : (int) $document->foreign_total_minor, $document->currency),
            'balance' => $invoice?->owedLabel(),
            'due' => $this->dueText(),
            'overdueDays' => $invoice?->daysOverdue(),
            'validUntil' => $document instanceof Quote ? $document->valid_until?->format('j M Y') : null,
            'link' => $invoice !== null && $invoice->balance() > 0 ? $invoice->payment_link_url : null,
        ]);
    }

    /** @return list<Attachment> */
    public function attachments(): array
    {
        $company = $this->company;
        $document = $this->document;

        return [Attachment::fromData(
            fn () => app(CurrentCompany::class)->run($company, fn () => app(InvoicePdf::class)->render($company, $document->fresh() ?? $document)),
            InvoicePdf::filename($document),
        )->withMime('application/pdf')];
    }

    private function dueText(): ?string
    {
        return $this->document instanceof Invoice ? $this->document->due_date->format('j M Y') : null;
    }
}
