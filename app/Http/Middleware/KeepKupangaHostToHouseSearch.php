<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Kupanga;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Kupanga host serves house search only. Any other address on it (a
 * landlord's own pages, the dashboard, sign-in) belongs to the main site,
 * so it is sent there with the same path and query.
 */
class KeepKupangaHostToHouseSearch
{
    /** Paths the Kupanga host answers itself. */
    private const OWN_PATHS = [
        '/',
        'browse',
        'browse/*',
        'livewire/*',
        'locale',
        'privacy',
        'up',
        'service-worker.js',
        '.well-known/*',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (! Kupanga::isHost($request) || $request->is(...self::OWN_PATHS)) {
            return $next($request);
        }

        $query = $request->getQueryString();

        return redirect()->away(Kupanga::mainUrl($request->path()).($query ? '?'.$query : ''));
    }
}
