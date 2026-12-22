<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\KupangaReview;
use App\Filament\Operator\Resources\MyHouses\Pages\CreateMyHouse;
use App\Filament\Operator\Resources\MyHouses\Pages\EditMyHouse;
use App\Models\Client;
use App\Models\Location;
use App\Models\Plan;
use App\Models\Property;
use App\Models\SuperAdminUser;
use App\Models\Unit;
use App\Services\Kupanga\ListingReview;
use App\Services\Kupanga\OwnerSignup;
use App\Services\Marketplace\ListingSearch;
use App\Services\Sms\Sms;
use Database\Seeders\PlanSeeder;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Stancl\Tenancy\Facades\Tenancy;

/*
| Kupanga review: a house from a Listing-plan owner stays private until BJP
| staff approve it; the owner hears the decision by SMS.
*/

beforeEach(function () {
    $this->seed(PlanSeeder::class);
    Storage::fake('public');
    Storage::fake('b2');
    Storage::fake('b2_public');

    $this->texts = [];
    $this->mock(Sms::class, function ($mock): void {
        $mock->shouldReceive('platform')->andReturnUsing(function (string $to, string $text): bool {
            $this->texts[] = ['to' => $to, 'text' => $text];

            return true;
        });
    });

    $this->owner = app(OwnerSignup::class)->createOwner('Juma Mrisho', '+255712345678', 'nyumba-yangu');

    // The owner adds a house from their dashboard.
    Filament::setCurrentPanel(Filament::getPanel('operator'));
    tenancy()->initialize(Client::query()->findOrFail($this->owner->tenant_id));
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->owner->tenant_id);
    $this->actingAs($this->owner, 'web');

    Livewire::test(CreateMyHouse::class)->fillForm([
        'region' => 'Dar es Salaam', 'district' => 'Kinondoni', 'area' => 'Sinza Mori',
        'type' => Unit::TYPE_APARTMENT, 'rent_amount' => 350000, 'description' => 'Two bedrooms.',
        'photos' => [UploadedFile::fake()->image('front.jpg', 40, 40)],
    ])->call('create')->assertHasNoFormErrors();

    $this->unit = Unit::query()->sole();
    Tenancy::end();
    auth('web')->logout();

    $this->admin = SuperAdminUser::create(['name' => 'BJP Admin', 'email' => 'admin@bjp.test', 'password' => 'password']);
});

afterEach(fn () => Tenancy::end());

function shownOnKupanga(Unit $unit): bool
{
    return app(ListingSearch::class)->isListed($unit);
}

it('keeps a new house private until it is approved', function () {
    expect($this->unit->review_status)->toBe(Unit::REVIEW_PENDING)
        ->and(shownOnKupanga($this->unit))->toBeFalse();

    $this->get('/browse')->assertOk()->assertDontSee('Nyumba 1');
});

it('lets BJP staff approve a house, which goes live and the owner is texted', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs($this->admin, 'super_admin');

    Livewire::test(KupangaReview::class)
        ->assertCanSeeTableRecords([$this->unit])
        ->callTableAction('approve', $this->unit)
        ->assertHasNoTableActionErrors();

    $this->unit->refresh();

    expect($this->unit->review_status)->toBe(Unit::REVIEW_APPROVED)
        ->and($this->unit->reviewed_at)->not->toBeNull()
        ->and(shownOnKupanga($this->unit))->toBeTrue()
        ->and(end($this->texts)['to'])->toBe('+255712345678')
        ->and(end($this->texts)['text'])->toContain('sasa inaonekana kwa wapangaji');
});

it('lets BJP staff turn a house down with a reason the owner reads', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs($this->admin, 'super_admin');

    Livewire::test(KupangaReview::class)
        ->callTableAction('reject', $this->unit, ['reason' => 'Photos are too dark'])
        ->assertHasNoTableActionErrors();

    $this->unit->refresh();

    expect($this->unit->review_status)->toBe(Unit::REVIEW_REJECTED)
        ->and($this->unit->review_note)->toBe('Photos are too dark')
        ->and(shownOnKupanga($this->unit))->toBeFalse()
        ->and(end($this->texts)['text'])->toContain('Photos are too dark');
});

it('sends an approved house back to review when the owner changes it', function () {
    app(ListingReview::class)->approve($this->unit);

    Filament::setCurrentPanel(Filament::getPanel('operator'));
    tenancy()->initialize(Client::query()->findOrFail($this->owner->tenant_id));
    $this->actingAs($this->owner, 'web');

    Livewire::test(EditMyHouse::class, ['record' => $this->unit->getRouteKey()])
        ->fillForm(['description' => 'Call me on WhatsApp for cheap deals'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->unit->refresh()->review_status)->toBe(Unit::REVIEW_PENDING)
        ->and(shownOnKupanga($this->unit))->toBeFalse();
});

it('leaves units of paying clients listed without review', function () {
    $client = Client::create(['slug' => 'njiro', 'name' => 'Njiro Homes', 'status' => 'active', 'plan_id' => Plan::query()->where('slug', 'pro')->value('id')]);
    tenancy()->initialize($client);
    $property = Property::create(['location_id' => Location::create(['name' => 'Njiro', 'district' => 'Arusha', 'region' => 'Arusha'])->id, 'name' => 'Njiro Court', 'status' => 'active']);
    $unit = Unit::create(['property_id' => $property->id, 'code' => 'R101', 'type' => 'room', 'status' => Unit::STATUS_VACANT, 'rent_amount' => 300_000_00, 'rent_currency' => 'TZS', 'billing_cycle' => 'monthly', 'on_marketplace' => true]);
    Tenancy::end();

    expect($unit->review_status)->toBeNull()
        ->and(shownOnKupanga($unit))->toBeTrue();
});

it('shows the number waiting on the console menu', function () {
    expect(KupangaReview::getNavigationBadge())->toBe('1');
});
