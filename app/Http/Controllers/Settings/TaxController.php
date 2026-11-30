<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Enums\EntityType;
use App\Enums\GstFiledBy;
use App\Enums\GstRegistration;
use App\Http\Controllers\Controller;
use App\Models\CompanyLut;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Tax\GstStates;
use App\Support\CurrentCompany;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings › Tax (D159): the company's GST registration (type, state, GSTIN), its TAN for
 * TDS, and who files the returns. Registered companies need a GSTIN whose first two digits
 * are their state. It also keeps the letters of undertaking (LUT) exports go out under
 * (D174). No design board covers it (v2): it uses the Settings card layout.
 */
final class TaxController extends Controller
{
    public function index(CurrentCompany $current): Response
    {
        $company = $current->require();

        return Inertia::render('settings/tax', [
            'tax' => [
                'gstRegistration' => $company->gst_registration->value,
                'stateCode' => $company->state_code,
                'gstin' => $company->gstin,
                'tan' => $company->tan,
                'gstFiledBy' => $company->gst_filed_by->value,
                'entityType' => $company->entity_type->value,
            ],
            'luts' => CompanyLut::query()->orderByDesc('valid_from')->get()->map(fn (CompanyLut $l) => [
                'id' => $l->id, 'arn' => $l->arn, 'filedOn' => $l->filed_on->toDateString(), 'validFrom' => $l->valid_from->toDateString(),
                'validTo' => $l->valid_to->toDateString(), 'current' => CarbonImmutable::today()->betweenIncluded($l->valid_from, $l->valid_to),
            ])->values(),
            'today' => CarbonImmutable::today()->toDateString(),
            'options' => [
                'registrations' => array_map(fn (GstRegistration $r) => ['value' => $r->value, 'label' => $r->label()], GstRegistration::cases()),
                'states' => GstStates::options(),
                'filedBy' => array_map(fn (GstFiledBy $f) => ['value' => $f->value, 'label' => $f->label()], GstFiledBy::cases()),
                'entityTypes' => array_map(fn (EntityType $e) => ['value' => $e->value, 'label' => $e->label()], EntityType::cases()),
            ],
        ]);
    }

    public function update(Request $request, CurrentCompany $current): RedirectResponse
    {
        $company = $current->require();
        $request->merge([
            'gstin' => self::normalise($request->input('gstin')),
            'tan' => self::normalise($request->input('tan')),
        ]);

        $data = $request->validate([
            'gst_registration' => ['required', Rule::enum(GstRegistration::class)],
            'state_code' => ['nullable', Rule::in(array_keys(GstStates::ALL))],
            'gstin' => ['nullable', 'regex:'.GstStates::GSTIN_PATTERN],
            'tan' => ['nullable', 'regex:'.GstStates::TAN_PATTERN],
            'gst_filed_by' => ['required', Rule::enum(GstFiledBy::class)],
            'entity_type' => ['nullable', Rule::enum(EntityType::class)],
        ], [
            'gstin.regex' => 'A GSTIN is 15 characters, like 27ABCDE1234F1Z5.',
            'tan.regex' => 'A TAN is 10 characters, like PNEV01234B.',
        ]);

        validator($data)->after(function (Validator $v) use ($data): void {
            $registered = $data['gst_registration'] !== GstRegistration::Unregistered->value;

            if ($registered && ($data['gstin'] ?? null) === null) {
                $v->errors()->add('gstin', 'A registered company needs its GSTIN.');
            }

            if (($data['state_code'] ?? null) === null && ($registered || ($data['gstin'] ?? null) !== null)) {
                $v->errors()->add('state_code', 'Choose the state the company is registered in.');
            }

            if (($data['gstin'] ?? null) !== null && ($data['state_code'] ?? null) !== null && ! str_starts_with((string) $data['gstin'], (string) $data['state_code'])) {
                $v->errors()->add('gstin', 'This GSTIN is for state '.substr((string) $data['gstin'], 0, 2).', not '.$data['state_code'].'. The first two digits are the state code.');
            }
        })->validate();

        $company->update([...$data, 'entity_type' => $data['entity_type'] ?? $company->entity_type->value]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Tax details saved']);

        return back();
    }

    public function storeLut(Request $request, CurrentCompany $current): RedirectResponse
    {
        $company = $current->require();
        $request->merge(['arn' => self::normalise($request->input('arn'))]);
        $data = $request->validate([
            'arn' => ['required', 'string', 'regex:/^[A-Z0-9]{10,32}$/'],
            'filed_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'valid_from' => ['required', 'date_format:Y-m-d'],
            'valid_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:valid_from'],
        ], [
            'arn.required' => 'Enter the ARN from the LUT acknowledgement.',
            'arn.regex' => 'An ARN is letters and digits, like AD270426000123X.',
            'valid_to.after_or_equal' => 'It can’t end before it starts.',
        ]);

        $overlaps = CompanyLut::query()->whereDate('valid_from', '<=', $data['valid_to'])->whereDate('valid_to', '>=', $data['valid_from'])->exists();

        if ($overlaps) {
            throw ValidationException::withMessages(['valid_from' => 'Another LUT already covers part of these dates.']);
        }

        /** @var User $user */
        $user = $request->user();
        CompanyLut::query()->create([...$data, 'company_id' => $company->id, 'created_by' => $user->id]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'LUT '.$data['arn'].' added']);

        return back();
    }

    public function destroyLut(CompanyLut $lut): RedirectResponse
    {
        // Invoices issued under it keep their ARN; the row goes only while nothing points at it.
        if (Invoice::query()->where('lut_id', $lut->id)->exists()) {
            throw ValidationException::withMessages(['lut' => 'Invoices were issued under this LUT, so it stays for the record.']);
        }

        $lut->delete();
        Inertia::flash('toast', ['type' => 'success', 'message' => 'LUT removed']);

        return back();
    }

    private static function normalise(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = strtoupper((string) preg_replace('/\s+/', '', $value));

        return $value === '' ? null : $value;
    }
}
