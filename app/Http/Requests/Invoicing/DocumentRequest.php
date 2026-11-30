<?php

declare(strict_types=1);

namespace App\Http\Requests\Invoicing;

use App\Enums\AttributionMode;
use App\Enums\CategoryKind;
use App\Enums\Currency;
use App\Enums\GstSupply;
use App\Enums\ProjectStatus;
use App\Models\Client;
use App\Models\Company;
use App\Models\CompanyLut;
use App\Services\Invoicing\BillingMath;
use App\Support\CurrentCompany;
use App\Support\Fx;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * The fields an invoice, a quote and a recurring invoice share (D166–D168): the client, the
 * income category, project and who brought the work in, notes and terms, and the lines,
 * priced by BillingMath for the client's place of supply. Each document adds its dates. A
 * client billed in a foreign currency (D173) needs the rate; its prices are in that currency.
 *
 * @phpstan-import-type Line from BillingMath
 */
abstract class DocumentRequest extends FormRequest
{
    /** @var list<Line>|null */
    private ?array $priced = null;

    /** Whether the income category is required (quotes may leave it for later). */
    protected bool $needsCategory = true;

    /** @return array<string, mixed> the document's own fields */
    abstract protected function documentRules(Company $company): array;

    /** The record being edited, if any: its archived picks stay allowed. */
    abstract protected function current(): ?object;

    public function authorize(): bool
    {
        return $this->user()?->can('action.invoices.manage') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $company = app(CurrentCompany::class)->require();
        $current = $this->current();
        $value = fn (string $key): mixed => $current->{$key} ?? null;
        $keepOr = fn (string $table, mixed $id, Closure $active) => Rule::exists($table, 'id')
            ->where('company_id', $company->id)
            ->where(fn ($q) => $active($q)->when($id !== null, fn ($w) => $w->orWhere('id', $id)));

        return [
            'client_id' => ['required', 'integer', $keepOr('clients', $value('client_id'), fn ($q) => $q->whereNull('archived_at')->whereNull('deleted_at'))],
            'category_id' => [$this->needsCategory ? 'required' : 'nullable', 'integer', Rule::exists('categories', 'id')->where('company_id', $company->id)->where('kind', CategoryKind::Income->value)
                ->where(fn ($q) => $q->whereNull('archived_at')->when($value('category_id') !== null, fn ($w) => $w->orWhere('id', $value('category_id'))))],
            'brought_in_by' => [$company->attribution_mode === AttributionMode::JvPooled || ! $this->needsCategory ? 'nullable' : 'required', 'integer',
                $keepOr('partners', $value('brought_in_by'), fn ($q) => $q->whereNull('archived_at'))],
            'project_id' => ['nullable', 'integer', $keepOr('projects', $value('project_id'), fn ($q) => $q->where('status', ProjectStatus::Active->value))],
            'notes' => ['nullable', 'string', 'max:2000'],
            'terms' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:'.BillingMath::MAX_LINES],
            'exchange_rate' => ['nullable', 'string', 'max:16'],
            'export_option' => ['nullable', Rule::in(['lut', 'igst'])],
            ...$this->documentRules($company),
        ];
    }

    /** @return list<Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->has('client_id') || $validator->errors()->has('lines')) {
                return;
            }

            if (! $this->currency()->isHome() && $this->rate() === null) {
                $validator->errors()->add('exchange_rate', 'Enter the rate in rupees per '.$this->currency()->value.', like 83.25.');

                return;
            }

            try {
                $this->lines();
            } catch (ValidationException $e) {
                foreach ($e->errors() as $key => $messages) {
                    $validator->errors()->add($key, $messages[0]);
                }
            }
        }];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'client_id.required' => 'Pick a client.',
            'client_id.exists' => 'Pick an active client.',
            'category_id.required' => 'Pick the income category.',
            'category_id.exists' => 'Pick an active income category.',
            'brought_in_by.required' => 'Pick the partner who brought the work in.',
            'brought_in_by.exists' => 'Pick an active partner.',
            'project_id.exists' => 'Pick an active project.',
            'lines.required' => 'Add at least one line.',
            'lines.min' => 'Add at least one line.',
        ];
    }

    public function client(): Client
    {
        /** @var Client */
        return Client::query()->withTrashed()->findOrFail($this->integer('client_id'));
    }

    public function supply(): GstSupply
    {
        return BillingMath::supply(app(CurrentCompany::class)->require(), $this->client());
    }

    /** What the document is billed in: the client's currency (D173). */
    public function currency(): Currency
    {
        return $this->client()->currency;
    }

    /** Rupees per unit in millionths, for a foreign-currency document. */
    public function rate(): ?int
    {
        return $this->currency()->isHome() ? null : Fx::parseRate($this->input('exchange_rate'));
    }

    /**
     * Whether an export goes with IGST (D174): as chosen, else when no LUT covers the date.
     * Issuing decides again; this prices the draft.
     */
    public function exportOption(): ?string
    {
        $company = app(CurrentCompany::class)->require();

        if ($this->supply() !== GstSupply::Export || ! $company->gst_registration->isRegular()) {
            return null;
        }

        $chosen = $this->input('export_option');

        if ($chosen === 'lut' || $chosen === 'igst') {
            return $chosen;
        }

        return CompanyLut::inForce($company, $this->dateField('issue_date') ?? CarbonImmutable::today()) !== null ? 'lut' : 'igst';
    }

    /** @return list<Line> */
    public function lines(): array
    {
        $input = $this->input('lines');

        return $this->priced ??= BillingMath::lines(app(CurrentCompany::class)->require(), $this->supply(), is_array($input) ? $input : [], $this->rate(), $this->exportOption() === 'igst');
    }

    /** @return array<string, mixed> the shared fields, ready to fill */
    public function shared(): array
    {
        $company = app(CurrentCompany::class)->require();
        $client = $this->client();

        return [
            'client_id' => $client->id,
            'supply' => BillingMath::supply($company, $client)->value,
            'place_of_supply' => BillingMath::placeOfSupply($company, $client),
            'category_id' => $this->filled('category_id') ? $this->integer('category_id') : null,
            'brought_in_by' => $this->filled('brought_in_by') ? $this->integer('brought_in_by') : null,
            'project_id' => $this->filled('project_id') ? $this->integer('project_id') : null,
            'notes' => $this->filled('notes') ? trim($this->string('notes')->toString()) : null,
            'terms' => $this->filled('terms') ? trim($this->string('terms')->toString()) : null,
            'currency' => $this->currency()->value,
            'exchange_rate_micro' => $this->rate(),
            'foreign_total_minor' => BillingMath::foreignTotal($this->lines()),
            ...BillingMath::totals($this->lines()),
        ];
    }

    protected function dateField(string $key): ?CarbonImmutable
    {
        return $this->filled($key) ? (CarbonImmutable::createFromFormat('!Y-m-d', $this->string($key)->toString()) ?: null) : null;
    }
}
