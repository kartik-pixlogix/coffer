<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One filing or payment due (D185): GSTR-3B for October, TDS returns for Q2, AOC-4 for the
 * last year… Marked done (with who and when, and a note such as the ARN) or still pending.
 *
 * @property int $id
 * @property int $company_id
 * @property string $key
 * @property string $title
 * @property string $authority GST | TDS | Income tax | ROC
 * @property string $period
 * @property CarbonImmutable $due_on
 * @property CarbonImmutable|null $done_at
 * @property int|null $done_by
 * @property string|null $note
 * @property int|null $reminded_days how many days before the due date the last reminder went
 * @property-read User|null $doneBy
 */
#[Fillable(['company_id', 'key', 'title', 'authority', 'period', 'due_on', 'done_at', 'done_by', 'note', 'reminded_days'])]
class ComplianceItem extends Model
{
    use Audited;
    use BelongsToCompany;

    protected function casts(): array
    {
        return ['due_on' => 'immutable_date', 'done_at' => 'immutable_datetime', 'reminded_days' => 'integer'];
    }

    /** @return BelongsTo<User, $this> */
    public function doneBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'done_by');
    }

    public function isOverdue(CarbonImmutable $today): bool
    {
        return $this->done_at === null && $this->due_on->lt($today);
    }

    public function auditLabel(): string
    {
        return $this->title.' · '.$this->period;
    }
}
