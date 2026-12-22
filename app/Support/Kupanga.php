<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Kupanga Tanzania: the public house search on its own host
 * (config app.kupanga_domain / KUPANGA_DOMAIN). Same app and data as PMS.
 */
final class Kupanga
{
    public const NAME = 'Kupanga Tanzania';

    public static function domain(): ?string
    {
        $domain = config('app.kupanga_domain');

        return is_string($domain) && $domain !== '' ? $domain : null;
    }

    public static function enabled(): bool
    {
        return self::domain() !== null;
    }

    /**
     * An address on the main PMS site. Plain route() links would point at
     * the Kupanga host while a visitor is on it, where `/` is house search.
     */
    public static function mainUrl(string $path = ''): string
    {
        if (! self::enabled()) {
            return url($path);
        }

        $path = ltrim($path, '/');

        return rtrim((string) config('app.url'), '/').($path === '' ? '' : '/'.$path);
    }

    public static function isHost(Request $request): bool
    {
        return self::enabled() && $request->getHost() === self::domain();
    }
}
