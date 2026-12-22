<?php

declare(strict_types=1);

namespace App\Services\Kupanga;

use App\Models\BlockedPhone;
use App\Models\Client;
use App\Models\Plan;
use App\Models\User;
use App\Services\Sms\Sms;
use App\Support\ReservedSlugs;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Propaganistas\LaravelPhone\PhoneNumber;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

/**
 * "List your house" on Kupanga Tanzania: an owner proves their phone with
 * an SMS code, then gets their own free workspace (a Client on the Listing
 * plan) and an owner account that signs in with that phone.
 *
 * One account per phone number, Tanzanian numbers only, and code requests
 * are limited per phone and per visitor IP to keep bots out.
 */
class OwnerSignup
{
    public const CODE_TTL_MINUTES = 10;

    /** Wrong guesses allowed on one code before it is thrown away. */
    public const MAX_CODE_ATTEMPTS = 5;

    /** Codes per phone number per hour. */
    public const CODES_PER_PHONE = 3;

    /** Codes per visitor IP per hour. */
    public const CODES_PER_IP = 10;

    public function __construct(private readonly Sms $sms) {}

    /** E.164 for a valid Tanzanian number (0712…, 712…, +255712…), else null. */
    public static function normalisePhone(string $input): ?string
    {
        try {
            $number = new PhoneNumber(trim($input), 'TZ');

            return $number->isValid() && $number->isOfCountry('TZ') ? $number->formatE164() : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** Whether a staff or owner account already uses this phone. */
    public static function phoneTaken(string $phone): bool
    {
        return BlockedPhone::isBlocked($phone)
            || User::query()
                ->where('type', User::TYPE_OPERATOR)
                ->where('phone', $phone)
                ->exists();
    }

    /**
     * Text a fresh 6-digit code to the phone. False when the hourly limit
     * for this phone or IP is reached (nothing is sent then).
     */
    public function sendCode(string $phone, string $ip): bool
    {
        $limits = [
            'kupanga-code:phone:'.$phone => self::CODES_PER_PHONE,
            'kupanga-code:ip:'.$ip => self::CODES_PER_IP,
        ];

        foreach ($limits as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                return false;
            }
        }

        foreach (array_keys($limits) as $key) {
            RateLimiter::hit($key, 3600);
        }

        $code = (string) random_int(100000, 999999);

        Cache::put($this->codeKey($phone), [
            'hash' => Hash::make($code),
            'attempts' => 0,
        ], now()->addMinutes(self::CODE_TTL_MINUTES));

        if (app()->isLocal()) {
            // NextSMS test mode delivers nothing; let a developer finish the flow.
            Log::info('Kupanga sign-up code', ['phone' => $phone, 'code' => $code]);
        }

        $this->sms->platform($phone, (string) __('kupanga.sms_code', ['code' => $code]), 'kupanga_signup_code');

        return true;
    }

    /** Seconds until this phone or IP may ask for another code. */
    public function retryAfter(string $phone, string $ip): int
    {
        return max(
            RateLimiter::availableIn('kupanga-code:phone:'.$phone),
            RateLimiter::availableIn('kupanga-code:ip:'.$ip),
        );
    }

    /** Check a typed code. A right code is used up; too many wrong ones void it. */
    public function checkCode(string $phone, string $code): bool
    {
        $key = $this->codeKey($phone);
        $entry = Cache::get($key);

        if (! is_array($entry) || ! isset($entry['hash'], $entry['attempts'])) {
            return false;
        }

        if (Hash::check(trim($code), (string) $entry['hash'])) {
            Cache::forget($key);

            return true;
        }

        $attempts = (int) $entry['attempts'] + 1;

        if ($attempts >= self::MAX_CODE_ATTEMPTS) {
            Cache::forget($key);
        } else {
            Cache::put($key, ['hash' => $entry['hash'], 'attempts' => $attempts], now()->addMinutes(self::CODE_TTL_MINUTES));
        }

        return false;
    }

    /**
     * Create the owner's free workspace and account. The phone must already
     * be verified with checkCode().
     */
    public function createOwner(string $name, string $phone, string $password): User
    {
        $plan = Plan::query()->where('slug', Plan::LISTING_SLUG)->firstOrFail();
        $name = trim($name);

        return DB::transaction(function () use ($plan, $name, $phone, $password): User {
            $client = Client::create([
                'slug' => $this->uniqueSlug($name),
                'name' => $name,
                'contact_phone' => $phone,
                'status' => 'active',
                'plan_id' => $plan->id,
                'source' => Client::SOURCE_KUPANGA,
                'is_demo' => false,
            ]);

            $registrar = app(PermissionRegistrar::class);
            $previousTeam = $registrar->getPermissionsTeamId();
            $registrar->setPermissionsTeamId($client->id);

            try {
                $user = User::create([
                    'tenant_id' => $client->id,
                    'type' => User::TYPE_OPERATOR,
                    'name' => $name,
                    'email' => null,
                    'phone' => $phone,
                    'password' => $password,
                    'status' => User::STATUS_ACTIVE,
                    'locale' => 'sw',
                    'must_change_password' => false,
                ]);
                // No PMS tour: their dashboard is just "My houses".
                $user->forceFill(['phone_verified_at' => now(), 'onboarding_completed_at' => now()])->save();
                $user->assignRole('owner');
            } finally {
                $registrar->setPermissionsTeamId($previousTeam);
            }

            return $user;
        });
    }

    /** A workspace address from the owner's name, e.g. "juma-mrisho-k3p9". */
    private function uniqueSlug(string $name): string
    {
        $base = Str::limit(Str::slug($name), 24, '') ?: 'owner';
        $base = rtrim($base, '-');

        do {
            $slug = $base.'-'.Str::lower(Str::random(4));
        } while (ReservedSlugs::isReserved($slug)
            || Client::withTrashed()->where('slug', $slug)->orWhere('id', $slug)->exists());

        return $slug;
    }

    private function codeKey(string $phone): string
    {
        return 'kupanga-code:'.$phone;
    }
}
