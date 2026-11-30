<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A payment reminder sent for an invoice (D170), one per step of the schedule, so a rerun of
 * `coffer:invoice-reminders` never sends the same step twice.
 *
 * @property int $id
 * @property int $invoice_id
 * @property int $offset_days
 * @property CarbonImmutable $sent_at
 */
#[Fillable(['company_id', 'invoice_id', 'offset_days', 'sent_at'])]
class InvoiceReminder extends Model
{
    use BelongsToCompany;

    protected function casts(): array
    {
        return ['offset_days' => 'integer', 'sent_at' => 'immutable_datetime'];
    }
}
