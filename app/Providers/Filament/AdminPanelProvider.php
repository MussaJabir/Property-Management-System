<?php

namespace App\Providers\Filament;

use App\Filament\Admin\Widgets\ClientsByPlanChartWidget;
use App\Filament\Admin\Widgets\NextSmsBalanceWidget;
use App\Filament\Admin\Widgets\PlatformOverviewWidget;
use App\Filament\Admin\Widgets\RecentClientsWidget;
use App\Filament\Auth\Login;
use App\Http\Controllers\Admin\FeedbackScreenshotController;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * Super admin panel — for the BJP / platform team. Lives at /admin.
 *
 * Auth: super_admin guard backed by the super_admin_users table.
 * Scope: global (no tenant context). Manages tenants, plans, subscriptions,
 *        platform settings.
 */
class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        $domain = config('app.admin_domain');
        if (is_string($domain) && $domain !== '') {
            // Own host, panel at its root; separate cookies from the client site.
            $panel->domain($domain);
        }

        return $panel
            ->default()
            ->id('admin')
            ->path(is_string($domain) && $domain !== '' ? '' : 'admin')
            ->login(Login::class)
            ->authGuard('super_admin')
            ->brandName('PMS Admin')
            ->colors([
                'primary' => Color::Teal,
            ])
            ->discoverResources(in: app_path('Filament/Admin/Resources'), for: 'App\\Filament\\Admin\\Resources')
            ->discoverPages(in: app_path('Filament/Admin/Pages'), for: 'App\\Filament\\Admin\\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Admin/Widgets'), for: 'App\\Filament\\Admin\\Widgets')
            ->widgets([
                PlatformOverviewWidget::class,
                NextSmsBalanceWidget::class,
                ClientsByPlanChartWidget::class,
                RecentClientsWidget::class,
            ])
            ->authenticatedRoutes(function (): void {
                Route::get('feedback/{report}/screenshot', FeedbackScreenshotController::class)
                    ->whereNumber('report')
                    ->name('feedback.screenshot');
            })
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
