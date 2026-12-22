<?php

use App\Http\Controllers\Kupanga\ContactOwnerController;
use App\Http\Controllers\OnboardingController;
use App\Http\Controllers\Operator\OpenRequestController;
use App\Http\Controllers\Operator\OperatorActivationController;
use App\Http\Controllers\Portal\LocaleController;
use App\Http\Controllers\PwaController;
use App\Http\Controllers\Sms\NextSmsCallbackController;
use App\Http\Middleware\EnsureTenantActive;
use App\Livewire\Kupanga\ListYourHouse;
use App\Livewire\Marketplace\Browse;
use App\Livewire\Marketplace\Room;
use App\Models\Plan;
use App\Support\Kupanga;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Stancl\Tenancy\Middleware\InitializeTenancyByPath;

// Kupanga Tanzania: house search on its own host when KUPANGA_DOMAIN is set.
// Registered first so its `/` wins over the landing page on that host.
// Route names stay the same, so every route('marketplace.*') link points there.
$kupanga = Kupanga::domain();

if ($kupanga !== null) {
    Route::domain($kupanga)->group(function (): void {
        Route::get('/', Browse::class)->name('marketplace.browse');

        // One listed room, inside that client's workspace (see below).
        Route::get('browse/{tenant}/{unit}', Room::class)
            ->middleware([InitializeTenancyByPath::class, EnsureTenantActive::class])
            ->name('marketplace.room');

        // Kupanga owners' houses: counted Call / WhatsApp taps.
        Route::get('browse/{tenant}/{unit}/contact/{channel}', ContactOwnerController::class)
            ->middleware([InitializeTenancyByPath::class, EnsureTenantActive::class, 'throttle:60,1'])
            ->name('marketplace.contact');
    });
}

Route::get('/', function () {
    return view('welcome', ['plans' => Plan::publicCatalogue()]);
})->name('home');

Route::post('locale', LocaleController::class)->name('locale.switch');

// Installable app (PWA). Registered before the /{tenant} routes so these
// single-segment paths aren't taken for a client slug.
Route::get('service-worker.js', [PwaController::class, 'serviceWorker'])->name('pwa.service-worker');
Route::get('manage/manifest.webmanifest', [PwaController::class, 'operatorManifest'])->name('pwa.operator-manifest');
Route::get('.well-known/assetlinks.json', [PwaController::class, 'assetLinks'])->name('pwa.asset-links');

if ($kupanga !== null) {
    // Old house-search links (already shared on WhatsApp) forward to Kupanga.
    Route::get('browse', fn (Request $request) => redirect()->away(
        route('marketplace.browse', $request->query()), 301,
    ));
    Route::get('browse/{tenant}/{unit}', fn (Request $request, string $tenant, string $unit) => redirect()->away(
        route('marketplace.room', ['tenant' => $tenant, 'unit' => $unit, ...$request->query()]), 301,
    ));
} else {
    // House search (Kupanga Tanzania): vacant units from every client that listed them.
    Route::get('browse', Browse::class)->name('marketplace.browse');

    // One listed room. It runs inside that client's workspace (like their
    // own room page) so the booking form and WhatsApp work unchanged; the
    // Livewire calls it makes re-run this middleware.
    Route::get('browse/{tenant}/{unit}', Room::class)
        ->middleware([InitializeTenancyByPath::class, EnsureTenantActive::class])
        ->name('marketplace.room');

    // Kupanga owners' houses: counted Call / WhatsApp taps.
    Route::get('browse/{tenant}/{unit}/contact/{channel}', ContactOwnerController::class)
        ->middleware([InitializeTenancyByPath::class, EnsureTenantActive::class, 'throttle:60,1'])
        ->name('marketplace.contact');
}

// Kupanga Tanzania "List your house": an owner signs up with their phone and
// gets a free workspace. On the main site, where their dashboard lives.
Route::get('list-your-house', ListYourHouse::class)
    ->middleware('throttle:60,1')
    ->name('kupanga.list');

// Short link in the SMS alert for a new request: opens it in the dashboard.
Route::get('r/{code}', OpenRequestController::class)
    ->where('code', '[0-9a-f]{8}')
    ->middleware('throttle:30,1')
    ->name('requests.short');

// Privacy policy (public; also the link the Play Store listing points to).
Route::view('privacy', 'privacy')->name('privacy');

// NextSMS delivery callback: server to server, no session or CSRF.
Route::post('webhooks/nextsms/{secret}', NextSmsCallbackController::class)
    ->withoutMiddleware([ValidateCsrfToken::class])
    ->middleware('throttle:240,1')
    ->name('sms.nextsms.callback');

// Onboarding tour: mark finished/skipped for the signed-in operator (web guard).
// No `auth` middleware needed — the controller stamps only the currently
// authenticated web user, so a guest request is a harmless no-op.
Route::post('manage/onboarding/complete', [OnboardingController::class, 'complete'])
    ->defaults('guard', 'web')
    ->name('operator.onboarding.complete');

// Operator (staff) account activation — central, one-time link from the invite.
Route::get('staff/activate/{user}/{token}', [OperatorActivationController::class, 'show'])->name('operator.activate');
Route::post('staff/activate/{user}/{token}', [OperatorActivationController::class, 'store'])->name('operator.activate.store');
