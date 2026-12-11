<?php

declare(strict_types=1);

namespace App\Http\Controllers\Sms;

use App\Services\Sms\DeliveryReports;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Delivery callback from NextSMS (Customer Profile → Customization →
 * Webhooks). The address carries a secret, since NextSMS does not sign
 * callbacks; a wrong secret gets a 404.
 */
class NextSmsCallbackController
{
    public function __invoke(Request $request, string $secret, DeliveryReports $reports): JsonResponse
    {
        $expected = (string) config('services.nextsms.callback_secret');
        abort_if($expected === '' || ! hash_equals($expected, $secret), 404);

        $payload = json_decode($request->getContent(), true, 512, JSON_BIGINT_AS_STRING);
        $applied = is_array($payload) ? $reports->applyPayload($payload) : 0;

        return response()->json(['ok' => true, 'applied' => $applied]);
    }
}
