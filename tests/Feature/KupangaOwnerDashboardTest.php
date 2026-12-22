<?php

declare(strict_types=1);

use App\Filament\Operator\Resources\MyHouses\HousePlace;
use App\Filament\Operator\Resources\MyHouses\MyHouseResource;
use App\Filament\Operator\Resources\MyHouses\Pages\CreateMyHouse;
use App\Filament\Operator\Resources\MyHouses\Pages\EditMyHouse;
use App\Filament\Operator\Resources\MyHouses\Pages\ListMyHouses;
use App\Models\Client;
use App\Models\Plan;
use App\Models\Property;
use App\Models\Unit;
use App\Models\User;
use App\Services\Kupanga\OwnerSignup;
use App\Services\Sms\Sms;
use App\Support\ListingOnly;
use Database\Seeders\PlanSeeder;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

/*
| Kupanga Tanzania owners on the free Listing plan: their dashboard is
| "My houses" only.
*/

beforeEach(function () {
    $this->seed(PlanSeeder::class);
    Storage::fake('public');
    Storage::fake('b2');
    Storage::fake('b2_public');
    $this->mock(Sms::class)->shouldIgnoreMissing();

    $this->owner = app(OwnerSignup::class)->createOwner('Juma Mrisho', '+255712345678', 'nyumba-yangu');
    auth('web')->logout();

    Filament::setCurrentPanel(Filament::getPanel('operator'));
});

afterEach(fn () => tenancy()->end());

/** Sign in as the owner with tenancy started, like a dashboard request. */
function actAsListingOwner(User $owner): void
{
    test()->actingAs($owner, 'web');
    tenancy()->initialize(Client::query()->findOrFail($owner->tenant_id));
    app(PermissionRegistrar::class)->setPermissionsTeamId($owner->tenant_id);
}

/** @return array<string, mixed> */
function houseForm(array $overrides = []): array
{
    return [
        'region' => 'Dar es Salaam', 'district' => 'Kinondoni', 'area' => 'Sinza Mori', 'street' => 'Near Mori stand',
        'type' => Unit::TYPE_APARTMENT, 'rent_amount' => 350000, 'bedrooms' => 2, 'bathrooms' => 1,
        'description' => 'Two bedrooms, water all day.', 'amenities' => ['water_247', 'parking'],
        'photos' => [UploadedFile::fake()->image('front.jpg', 40, 40)],
        ...$overrides,
    ];
}

it('treats a Kupanga owner as Listing-only and staff on paid plans as not', function () {
    expect(ListingOnly::user($this->owner))->toBeTrue();

    $client = Client::create(['slug' => 'acme', 'name' => 'Acme', 'status' => 'active', 'plan_id' => Plan::query()->where('slug', 'pro')->value('id')]);
    $staff = User::create(['tenant_id' => $client->id, 'type' => User::TYPE_OPERATOR, 'name' => 'Staff', 'email' => 'staff@acme.local', 'password' => 'password', 'status' => 'active']);

    expect(ListingOnly::user($staff))->toBeFalse();
});

it('sends a Listing-plan owner from any other dashboard page to My houses', function () {
    $this->actingAs($this->owner, 'web');

    $this->get('/manage')->assertRedirect(MyHouseResource::getUrl('index'));
    $this->get('/manage/renters')->assertRedirect(MyHouseResource::getUrl('index'));
    $this->get('/manage/units')->assertRedirect(MyHouseResource::getUrl('index'));
    $this->get('/manage/my-houses')->assertOk()->assertSee('My houses');
    $this->get('/manage/profile')->assertOk();
});

it('keeps My houses away from staff on full plans', function () {
    $client = Client::create(['slug' => 'acme', 'name' => 'Acme', 'status' => 'active', 'plan_id' => Plan::query()->where('slug', 'pro')->value('id')]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($client->id);
    $staff = User::create(['tenant_id' => $client->id, 'type' => User::TYPE_OPERATOR, 'name' => 'Staff', 'email' => 'staff@acme.local', 'password' => 'password', 'status' => 'active']);
    $staff->assignRole('owner');

    $this->actingAs($staff, 'web');

    $this->get('/manage/my-houses')->assertForbidden();
    $this->get('/manage')->assertOk();
});

it('lets the owner add a house with its place, rent and photos', function () {
    actAsListingOwner($this->owner);

    Livewire::test(CreateMyHouse::class)
        ->fillForm(houseForm())
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertRedirect(MyHouseResource::getUrl('index'));

    $unit = Unit::query()->with('property.location')->sole();

    expect($unit->code)->toBe('Nyumba 1')
        ->and($unit->rent_amount)->toBe(350_000_00)
        ->and($unit->rent_currency)->toBe('TZS')
        ->and($unit->status)->toBe(Unit::STATUS_VACANT)
        ->and($unit->on_marketplace)->toBeTrue()
        ->and($unit->amenities)->toBe(['water_247', 'parking'])
        ->and($unit->property->name)->toBe('Sinza Mori')
        ->and($unit->property->location->region)->toBe('Dar es Salaam')
        ->and($unit->property->location->district)->toBe('Kinondoni')
        ->and($unit->getMedia('photos'))->toHaveCount(1);
});

it('needs at least one photo', function () {
    actAsListingOwner($this->owner);

    Livewire::test(CreateMyHouse::class)
        ->fillForm(houseForm(['photos' => []]))
        ->call('create')
        ->assertHasFormErrors(['photos']);

    expect(Unit::query()->count())->toBe(0);
});

it('puts a second house in the same area under the same place', function () {
    actAsListingOwner($this->owner);
    $first = HousePlace::propertyFor(houseForm());
    $second = HousePlace::propertyFor(houseForm(['street' => null]));

    expect($second->id)->toBe($first->id)
        ->and(Property::query()->count())->toBe(1)
        ->and(HousePlace::nextCode($first, Unit::TYPE_ROOM))->toBe('Chumba 1');
});

it('moves a house to its new area when the owner edits where it is', function () {
    actAsListingOwner($this->owner);
    Livewire::test(CreateMyHouse::class)->fillForm(houseForm())->call('create');
    $unit = Unit::query()->sole();

    Livewire::test(EditMyHouse::class, ['record' => $unit->getRouteKey()])
        ->assertFormSet(['area' => 'Sinza Mori', 'region' => 'Dar es Salaam', 'rent_amount' => 350000])
        ->fillForm(['area' => 'Mwenge', 'rent_amount' => 400000])
        ->call('save')
        ->assertHasNoFormErrors();

    $unit->refresh()->load('property.location');

    expect($unit->property->location->name)->toBe('Mwenge')
        ->and($unit->rent_amount)->toBe(400_000_00);
});

it('lets the owner mark a house rented and available again', function () {
    actAsListingOwner($this->owner);
    Livewire::test(CreateMyHouse::class)->fillForm(houseForm())->call('create');
    $unit = Unit::query()->sole();

    Livewire::test(ListMyHouses::class)
        ->callTableAction('markRented', $unit)
        ->assertHasNoTableActionErrors();
    expect($unit->refresh()->status)->toBe(Unit::STATUS_OCCUPIED);

    Livewire::test(ListMyHouses::class)->callTableAction('markAvailable', $unit);
    expect($unit->refresh()->status)->toBe(Unit::STATUS_VACANT);
});

it('stops at the Listing plan limit of three houses', function () {
    actAsListingOwner($this->owner);

    foreach (['Sinza', 'Mwenge', 'Kijitonyama'] as $area) {
        Livewire::test(CreateMyHouse::class)->fillForm(houseForm(['area' => $area]))->call('create')->assertHasNoFormErrors();
    }

    expect(MyHouseResource::canCreate())->toBeFalse();
});

it('skips the PMS tour for Listing-plan owners', function () {
    expect($this->owner->fresh()->needsOnboarding())->toBeFalse();
});
