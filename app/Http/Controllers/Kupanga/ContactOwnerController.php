<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kupanga;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Unit;
use App\Services\Marketplace\ListingSearch;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Propaganistas\LaravelPhone\PhoneNumber;
use Throwable;

/**
 * "Call" and "WhatsApp" on a Kupanga house: counts the tap on the house,
 * then opens the phone dialler or WhatsApp. One count per visitor, house
 * and channel every 6 hours, so refreshing does not inflate the number.
 * Runs inside the landlord's workspace (path tenancy).
 */
class ContactOwnerController extends Controller
{
    public const CHANNELS = ['call', 'whatsapp'];

    private const COUNT_EVERY_SECONDS = 6 * 3600;

    public function __invoke(Request $request, ListingSearch $listings, string $unit, string $channel): RedirectResponse
    {
        abort_unless(in_array($channel, self::CHANNELS, true), 404);

        $client = tenant();
        abort_unless($client instanceof Client, 404);

        $house = Unit::query()->find($unit);
        abort_unless($house instanceof Unit && $listings->isListed($house), 404);

        $target = $channel === 'call'
            ? self::telUrl($client)
            : $client->whatsappUrl(__('marketplace.room_whatsapp_text', ['room' => $house->publicTitle()]));
        abort_if($target === null, 404);

        $key = 'kupanga-tap:'.$channel.':'.$house->getKey().':'.$request->ip();
        if (RateLimiter::attempt($key, 1, fn (): bool => true, self::COUNT_EVERY_SECONDS)) {
            // Query builder: no updated_at bump and no audit entry for a count.
            Unit::query()->whereKey($house->getKey())->toBase()->increment($channel === 'call' ? 'call_taps' : 'whatsapp_taps');
        }

        return redirect()->away($target);
    }

    public static function telUrl(Client $client): ?string
    {
        try {
            $number = new PhoneNumber(trim((string) $client->contact_phone), 'TZ');

            return $number->isValid() ? 'tel:'.$number->formatE164() : null;
        } catch (Throwable) {
            return null;
        }
    }
}
