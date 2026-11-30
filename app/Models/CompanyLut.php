<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A letter of undertaking (GST RFD-11) for a financial year (D174): while one covers an
 * invoice's date, exports go out zero-rated without IGST, and the invoice quotes its ARN.
 *
 * @property int $id
 * @property int $company_id
 * @property string $arn
 * @property CarbonImmutable $filed_on
 * @property CarbonImmutable $valid_from
 * @property CarbonImmutable $valid_to
 * @property int|null $created_by
 */
#[Fillable(['company_id', 'arn', 'filed_on', 'valid_from', 'valid_to', 'created_by'])]
class CompanyLut extends Model
{
    use Audited;
    use BelongsToCompany;

    protected function casts(): array
    {
        return ['filed_on' => 'immutable_date', 'valid_from' => 'immutable_date', 'valid_to' => 'immutable_date'];
    }

    /** The company's LUT in force on a date, if any. */
    public static function inForce(Company $company, CarbonImmutable $date): ?self
    {
        return self::query()->withoutGlobalScope('company')->where('company_id', $company->id)
            ->whereDate('valid_from', '<=', $date->toDateString())->whereDate('valid_to', '>=', $date->toDateString())
            ->orderByDesc('valid_from')->first();
    }

    public function auditLabel(): string
    {
        return 'LUT '.$this->arn;
    }
}
