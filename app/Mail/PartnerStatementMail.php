<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\Company;
use App\Models\Partner;
use App\Services\Partners\PartnerStatements;
use App\Support\CurrentCompany;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** A partner's monthly statement (D187), with the PDF attached. Queued. */
final class PartnerStatementMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public readonly Company $company, public readonly Partner $partner, public readonly string $month) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your statement for '.CarbonImmutable::parse($this->month.'-01')->format('F Y').' · '.($this->company->legal_name ?? $this->company->name));
    }

    public function content(): Content
    {
        $company = $this->company;
        $data = app(CurrentCompany::class)->run($company, fn () => app(PartnerStatements::class)->data($company, $this->partner, CarbonImmutable::parse($this->month.'-01')));

        return new Content(markdown: 'mail.partner-statement', with: [
            'partner' => $this->partner->name,
            'company' => $company->legal_name ?? $company->name,
            'month' => $data['month'],
            'closing' => PartnerStatements::money($data['closing']),
            'profit' => PartnerStatements::money($data['profit']),
        ]);
    }

    /** @return list<Attachment> */
    public function attachments(): array
    {
        $company = $this->company;
        $month = CarbonImmutable::parse($this->month.'-01');

        return [Attachment::fromData(
            fn () => app(CurrentCompany::class)->run($company, fn () => app(PartnerStatements::class)->render($company, $this->partner, $month)),
            PartnerStatements::filename($this->partner, $month),
        )->withMime('application/pdf')];
    }
}
