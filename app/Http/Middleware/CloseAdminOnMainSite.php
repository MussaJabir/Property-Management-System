<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * With the super-admin panel on its own host (app.admin_domain), any /admin
 * address on another host is a plain 404: the old login is closed.
 */
class CloseAdminOnMainSite
{
    public function handle(Request $request, Closure $next): Response
    {
        $domain = config('app.admin_domain');

        if (is_string($domain) && $domain !== '' && $request->getHost() !== $domain
            && ($request->is('admin') || $request->is('admin/*'))) {
            abort(404);
        }

        return $next($request);
    }
}
