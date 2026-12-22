<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Filament\Operator\Resources\MyHouses\MyHouseResource;
use App\Support\ListingOnly;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Owners on the free Listing plan see "My houses", their profile and the
 * feedback page; any other dashboard address takes them to "My houses".
 */
class KeepListingOwnersToMyHouses
{
    /** Route names a Listing-plan owner may open. */
    private const ALLOWED = [
        'filament.operator.resources.my-houses.*',
        'filament.operator.auth.*',
        'filament.operator.pages.feedback',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (! ListingOnly::user($request->user()) || $request->routeIs(...self::ALLOWED)) {
            return $next($request);
        }

        return redirect()->to(MyHouseResource::getUrl('index'));
    }
}
