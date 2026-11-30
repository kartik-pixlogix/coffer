<?php

declare(strict_types=1);

namespace App\Http\Controllers\Invoicing;

use App\Enums\Currency;
use App\Http\Controllers\Controller;
use App\Services\Fx\ExchangeRates;
use App\Support\CurrentCompany;
use App\Support\Fx;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The editor's "ECB rate" button (D171): the ECB reference rate for a currency on a date, as a
 * starting point to check against the RBI reference rate. JSON; rate-limited.
 */
final class ExchangeRatesController extends Controller
{
    public function show(Request $request, CurrentCompany $current, ExchangeRates $rates): JsonResponse
    {
        abort_unless($request->user()?->can('action.invoices.manage'), 403);

        $data = $request->validate([
            'currency' => ['required', Rule::enum(Currency::class)],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
        ]);

        $found = $rates->fetchEcb($current->require(), Currency::from($data['currency']), CarbonImmutable::parse($data['date']));

        return response()->json([
            'rate' => $found === null ? null : Fx::formatRate($found['rate']),
            'date' => $found['date'] ?? null,
        ]);
    }
}
