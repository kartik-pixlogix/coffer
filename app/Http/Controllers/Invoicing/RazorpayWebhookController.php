<?php

declare(strict_types=1);

namespace App\Http\Controllers\Invoicing;

use App\Http\Controllers\Controller;
use App\Models\InvoiceSettings;
use App\Services\Invoicing\RazorpayLinks;
use App\Services\Invoicing\RazorpayWebhook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Razorpay's webhook (D169), one URL per company: /webhooks/razorpay/{token}. The token finds
 * the company; the body must carry a valid signature for that company's webhook secret.
 * Anything Coffer can't record (a closed year, say) is logged and acknowledged, so Razorpay
 * doesn't keep retrying.
 */
final class RazorpayWebhookController extends Controller
{
    public function __invoke(Request $request, string $token, RazorpayWebhook $webhook): JsonResponse
    {
        $settings = strlen($token) === 40 ? InvoiceSettings::query()->withoutGlobalScope('company')->where('webhook_token', $token)->first() : null;

        if ($settings === null || $settings->razorpay_webhook_secret === null) {
            return response()->json(['status' => 'unknown'], 404);
        }

        $body = $request->getContent();

        if (! RazorpayLinks::verify($body, (string) $request->header('X-Razorpay-Signature', ''), $settings->razorpay_webhook_secret)) {
            Log::warning('Razorpay webhook with a bad signature', ['company' => $settings->company_id]);

            return response()->json(['status' => 'bad signature'], 401);
        }

        $event = json_decode($body, true);

        if (! is_array($event)) {
            return response()->json(['status' => 'malformed'], 400);
        }

        try {
            $result = $webhook->handle($settings, $event);
        } catch (ValidationException $e) {
            Log::warning('Razorpay payment not recorded', ['company' => $settings->company_id, 'errors' => $e->errors()]);
            $result = 'not recorded';
        }

        return response()->json(['status' => $result]);
    }
}
