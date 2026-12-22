<?php

declare(strict_types=1);

use App\Filament\Operator\Resources\MyHouses\MyHouseResource;
use App\Filament\Operator\Resources\MyHouses\Pages\ListMyHouses;
use App\Models\Client;
use App\Models\FeedbackReport;
use App\Models\Location;
use App\Models\Plan;
use App\Models\Property;
use App\Models\Unit;
use App\Services\Kupanga\ListingReview;
use App\Services\Kupanga\OwnerSignup;
use App\Services\Marketplace\ListingSearch;
use App\Services\Sms\Sms;
use Database\Seeders\PlanSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Stancl\Tenancy\Facades\Tenancy;

/*
| Kupanga listings last 30 days: an SMS reminder 3 days before, renewal
| from My houses, and "Get the full PMS" for owners who want more.
*/

beforeEach(function () {
    $this->seed(PlanSeeder::class);

    $this->texts = [];
    $this->mock(Sms::class, function ($mock): void {
        $mock->shouldReceive('platform')->andReturnUsing(function (string $to, string $text): bool {
            $this->texts[] = ['to' => $to, 'text' => $text];

            return true;
        });
    });

    $this->owner = app(OwnerSignup::class)->createOwner('Juma Mrisho', '+255712345678', 'nyumba-yangu');
    auth('web')->logout();
    $this->client = Client::query()->findOrFail($this->owner->tenant_id);

    tenancy()->initialize($this->client);
    $property = Property::create([
        'location_id' => Location::create(['name' => 'Sinza Mori', 'district' => 'Kinondoni', 'region' => 'Dar es Salaam'])->id,
        'name' => 'Sinza Mori', 'status' => 'active',
    ]);
    $this->unit = Unit::create([
        'property_id' => $property->id, 'code' => 'Nyumba 1', 'type' => Unit::TYPE_APARTMENT, 'status' => Unit::STATUS_VACANT,
        'rent_amount' => 350_000_00, 'rent_currency' => 'TZS', 'billing_cycle' => 'monthly', 'on_marketplace' => true,
    ]);
    Tenancy::end();

    app(ListingReview::class)->approve($this->unit);
    $this->texts = [];
});

afterEach(fn () => Tenancy::end());

function listed(Unit $unit): bool
{
    return app(ListingSearch::class)->isListed($unit->fresh());
}

it('lists an approved house for 30 days, then takes it off the search', function () {
    expect($this->unit->fresh()->listed_until->isSameDay(now()->addDays(30)))->toBeTrue()
        ->and(listed($this->unit))->toBeTrue();

    $this->travel(31)->days();

    expect(listed($this->unit))->toBeFalse()
        ->and($this->unit->fresh()->kupangaListingExpired())->toBeTrue()
        ->and(MyHouseResource::publicState($this->unit->fresh()))->toBe('expired');
});

it('texts the owner once, 3 days before the listing ends', function () {
    $this->travel(26)->days();
    $this->artisan('kupanga:remind-expiring')->assertSuccessful();
    expect($this->texts)->toBe([]);

    $this->travel(2)->days();
    $this->artisan('kupanga:remind-expiring')->assertSuccessful();
    $this->artisan('kupanga:remind-expiring')->assertSuccessful();

    expect($this->texts)->toHaveCount(1)
        ->and($this->texts[0]['to'])->toBe('+255712345678')
        ->and($this->texts[0]['text'])->toContain('manage/my-houses')
        ->and($this->unit->fresh()->expiry_reminded_at)->not->toBeNull();
});

it('does not remind for rented houses or houses of paying clients', function () {
    $this->unit->update(['status' => Unit::STATUS_OCCUPIED]);
    $this->travel(28)->days();

    $this->artisan('kupanga:remind-expiring')->assertSuccessful();

    expect($this->texts)->toBe([]);
});

it('lets the owner renew a house that is ending for another 30 days', function () {
    Filament::setCurrentPanel(Filament::getPanel('operator'));
    $this->travel(31)->days();

    tenancy()->initialize($this->client);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->client->id);
    $this->actingAs($this->owner, 'web');

    expect(MyHouseResource::canRenew($this->unit->fresh()))->toBeTrue();

    Livewire::test(ListMyHouses::class)
        ->callTableAction('renew', $this->unit)
        ->assertHasNoTableActionErrors();

    $unit = $this->unit->fresh();
    expect($unit->listed_until->isSameDay(now()->addDays(30)))->toBeTrue()
        ->and($unit->expiry_reminded_at)->toBeNull();

    Tenancy::end();
    expect(listed($this->unit))->toBeTrue();
});

it('hides Renew while the listing has more than a week left', function () {
    expect(MyHouseResource::canRenew($this->unit->fresh()))->toBeFalse();

    $this->travel(24)->days();

    expect(MyHouseResource::canRenew($this->unit->fresh()))->toBeTrue();
});

it('sends BJP an upgrade request once a day', function () {
    Notification::fake();
    Filament::setCurrentPanel(Filament::getPanel('operator'));
    tenancy()->initialize($this->client);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->client->id);
    $this->actingAs($this->owner, 'web');
    RateLimiter::clear('kupanga-upgrade:'.$this->owner->id);

    Livewire::test(ListMyHouses::class)->callAction('upgrade')->assertHasNoActionErrors();
    Livewire::test(ListMyHouses::class)->callAction('upgrade')->assertHasNoActionErrors();

    $requests = FeedbackReport::query()->get();

    expect($requests)->toHaveCount(1)
        ->and($requests[0]->message)->toContain('full PMS')
        ->and($requests[0]->message)->toContain('+255712345678')
        ->and($requests[0]->tenant_id)->toBe($this->client->id);
});

it('never expires units of paying clients', function () {
    $paying = Client::create(['slug' => 'njiro', 'name' => 'Njiro Homes', 'status' => 'active', 'plan_id' => Plan::query()->where('slug', 'pro')->value('id')]);
    tenancy()->initialize($paying);
    $property = Property::create(['location_id' => Location::create(['name' => 'Njiro', 'district' => 'Arusha', 'region' => 'Arusha'])->id, 'name' => 'Njiro Court', 'status' => 'active']);
    $unit = Unit::create(['property_id' => $property->id, 'code' => 'R101', 'type' => 'room', 'status' => Unit::STATUS_VACANT, 'rent_amount' => 300_000_00, 'rent_currency' => 'TZS', 'billing_cycle' => 'monthly', 'on_marketplace' => true]);
    Tenancy::end();

    $this->travel(400)->days();

    expect(listed($unit))->toBeTrue();
});
