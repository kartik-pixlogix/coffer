<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A matching rule (D178): when a line's narration contains the text (and money goes the right
 * way, on the right account), suggest an expense or income in a category, or ignore it. The
 * first active rule in order wins.
 *
 * @property int $id
 * @property int $company_id
 * @property int|null $money_account_id null for every account
 * @property string $name
 * @property string $contains
 * @property string $direction in | out | any
 * @property string $action expense | income | ignore
 * @property int|null $category_id
 * @property int|null $partner_id who brought income in, or the partner a cost is attributed to
 * @property int $position
 * @property bool $active
 * @property int|null $created_by
 * @property-read Category|null $category
 */
#[Fillable(['company_id', 'money_account_id', 'name', 'contains', 'direction', 'action', 'category_id', 'partner_id', 'position', 'active', 'created_by'])]
class BankRule extends Model
{
    use Audited;
    use BelongsToCompany;

    protected function casts(): array
    {
        return ['position' => 'integer', 'active' => 'boolean'];
    }

    /** Whether this rule applies to a line. */
    public function matches(BankLine $line): bool
    {
        if (! $this->active || ($this->money_account_id !== null && $this->money_account_id !== $line->money_account_id)) {
            return false;
        }

        if (($this->direction === 'in' && $line->amount_paise < 0) || ($this->direction === 'out' && $line->amount_paise > 0)) {
            return false;
        }

        return $this->contains !== '' && mb_stripos($line->narration, $this->contains) !== false;
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function auditLabel(): string
    {
        return 'Bank rule '.$this->name;
    }
}
