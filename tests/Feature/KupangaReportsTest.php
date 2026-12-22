<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\KupangaReports;
use App\Livewire\Kupanga\ListYourHouse;
use App\Livewire\Kupanga\ReportListing;
use App\Models\BlockedPhone;
use App\Models\Client;
use App\Models\ListingReport;
use App\Models\Location;
use App\Models\Plan;
use App\Models\Property;
use App\Models\SuperAdminUser;
use App\Models\Unit;
use App\Services\Kupanga\ListingReview;
use App\Services\Kupanga\OwnerSignup;
use App\Services\Marketplace\ListingSearch;
use App\Services\Sms\Sms;
use App\Support\ListingOnly;
use Database\Seeders\PlanSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Stancl\Tenancy\Facades\Tenancy;

/*
| Kupanga room page safety and counts: renters call or WhatsApp an owner
| through counted links, report a house; BJP staff hide it or block the
| owner.
*/

beforeEach(function () {
    $this->seed(PlanSeeder::class);
    $this->mock(Sms::class)->shouldIgnoreMissing(true);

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
    $this->roomUrl = route('marketplace.room', ['tenant' => $this->client->slug, 'unit' => $this->unit->id]);
});

afterEach(fn () => Tenancy::end());

it('shows Call and WhatsApp for an owner house instead of the enquiry form', function () {
    $this->get($this->roomUrl)
        ->assertOk()
        ->assertSee('Call the owner')
        ->assertSee(route('marketplace.contact', ['tenant' => $this->client->slug, 'unit' => $this->unit->id, 'channel' => 'call']), false)
        ->assertDontSeeLivewire('public.request-booking')
        ->assertSeeLivewire(ReportListing::class);
});

it('counts a call tap once per visitor and opens the dialler', function () {
    $url = route('marketplace.contact', ['tenant' => $this->client->slug, 'unit' => $this->unit->id, 'channel' => 'call']);

    $this->get($url)->assertRedirect('tel:+255712345678');
    $this->get($url)->assertRedirect('tel:+255712345678');

    expect($this->unit->fresh()->call_taps)->toBe(1)
        ->and($this->unit->fresh()->whatsapp_taps)->toBe(0);
});

it('counts a WhatsApp tap and opens WhatsApp with the house named', function () {
    $response = $this->get(route('marketplace.contact', ['tenant' => $this->client->slug, 'unit' => $this->unit->id, 'channel' => 'whatsapp']));

    expect($response->headers->get('Location'))->toStartWith('https://wa.me/255712345678?text=')
        ->and($this->unit->fresh()->whatsapp_taps)->toBe(1);
});

it('does not open contact links for a house that is not public', function () {
    $this->unit->forceFill(['review_status' => Unit::REVIEW_PENDING])->save();

    $this->get(route('marketplace.contact', ['tenant' => $this->client->slug, 'unit' => $this->unit->id, 'channel' => 'call']))->assertNotFound();
    $this->get(route('marketplace.contact', ['tenant' => $this->client->slug, 'unit' => $this->unit->id, 'channel' => 'sms']))->assertNotFound();
});

it('lets a renter report a house', function () {
    tenancy()->initialize($this->client);

    Livewire::test(ReportListing::class, ['unit' => $this->unit])
        ->set('reason', ListingReport::REASON_BROKER)
        ->set('note', 'He asked for a viewing fee')
        ->set('phone', '0754 111 222')
        ->call('send')
        ->assertHasNoErrors()
        ->assertSet('sent', true);
    Tenancy::end();

    $report = ListingReport::query()->sole();

    expect($report->tenant_id)->toBe($this->client->id)
        ->and($report->unit_id)->toBe($this->unit->id)
        ->and($report->reason)->toBe('broker')
        ->and($report->reporter_phone)->toBe('+255754111222')
        ->and($report->status)->toBe(ListingReport::STATUS_NEW);
});

it('needs a reason, and words when the reason is something else', function () {
    tenancy()->initialize($this->client);

    Livewire::test(ReportListing::class, ['unit' => $this->unit])->call('send')->assertHasErrors(['reason']);
    Livewire::test(ReportListing::class, ['unit' => $this->unit])->set('reason', 'other')->call('send')->assertHasErrors(['note']);
    Livewire::test(ReportListing::class, ['unit' => $this->unit])->set('reason', 'nonsense')->call('send')->assertHasErrors(['reason']);

    expect(ListingReport::query()->count())->toBe(0);
});

it('limits reports from one device', function () {
    tenancy()->initialize($this->client);
    RateLimiter::clear('kupanga-report:127.0.0.1');

    foreach (range(1, ReportListing::PER_HOUR) as $i) {
        Livewire::test(ReportListing::class, ['unit' => $this->unit])->set('reason', 'rented')->call('send')->assertHasNoErrors();
    }
    Livewire::test(ReportListing::class, ['unit' => $this->unit])->set('reason', 'rented')->call('send')->assertHasErrors(['reason']);

    expect(ListingReport::query()->count())->toBe(ReportListing::PER_HOUR);
});

it('lets BJP staff hide a reported house', function () {
    tenancy()->initialize($this->client);
    $report = ListingReport::create(['unit_id' => $this->unit->id, 'reason' => 'fake', 'status' => 'new']);
    Tenancy::end();

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(SuperAdminUser::create(['name' => 'BJP', 'email' => 'admin@bjp.test', 'password' => 'password']), 'super_admin');

    expect(KupangaReports::getNavigationBadge())->toBe('1');

    Livewire::test(KupangaReports::class)
        ->assertCanSeeTableRecords([$report])
        ->callTableAction('hide', $report, ['reason' => 'Photos are not of this house'])
        ->assertHasNoTableActionErrors();

    expect($this->unit->fresh()->review_status)->toBe(Unit::REVIEW_REJECTED)
        ->and(app(ListingSearch::class)->isListed($this->unit->fresh()))->toBeFalse()
        ->and($report->fresh()->status)->toBe(ListingReport::STATUS_HANDLED);
});

it('blocks an owner: account suspended, houses gone, phone cannot sign up again', function () {
    tenancy()->initialize($this->client);
    $report = ListingReport::create(['unit_id' => $this->unit->id, 'reason' => 'broker', 'status' => 'new']);
    Tenancy::end();

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(SuperAdminUser::create(['name' => 'BJP', 'email' => 'admin@bjp.test', 'password' => 'password']), 'super_admin');

    Livewire::test(KupangaReports::class)
        ->callTableAction('block', $report, ['reason' => 'Broker posing as owner'])
        ->assertHasNoTableActionErrors();

    expect($this->client->fresh()->status)->toBe('suspended')
        ->and(BlockedPhone::isBlocked('+255712345678'))->toBeTrue()
        ->and(app(ListingSearch::class)->isListed($this->unit->fresh()))->toBeFalse()
        ->and($report->fresh()->status)->toBe(ListingReport::STATUS_HANDLED);

    auth('super_admin')->logout();

    Livewire::test(ListYourHouse::class)
        ->set('name', 'Juma tena')
        ->set('phone', '0712 345 678')
        ->set('owns', true)
        ->call('sendCode')
        ->assertHasErrors(['phone']);
});

it('keeps paying clients out of the block button', function () {
    $paying = Client::create(['slug' => 'njiro', 'name' => 'Njiro Homes', 'status' => 'active', 'plan_id' => Plan::query()->where('slug', 'pro')->value('id')]);

    expect(ListingOnly::client($paying))->toBeFalse()
        ->and(ListingOnly::client($this->client))->toBeTrue();
});

it('keeps the enquiry form on houses of paying clients', function () {
    $paying = Client::create(['slug' => 'njiro', 'name' => 'Njiro Homes', 'status' => 'active', 'contact_phone' => '+255754000111', 'plan_id' => Plan::query()->where('slug', 'pro')->value('id')]);
    tenancy()->initialize($paying);
    $property = Property::create(['location_id' => Location::create(['name' => 'Njiro', 'district' => 'Arusha', 'region' => 'Arusha'])->id, 'name' => 'Njiro Court', 'status' => 'active']);
    $unit = Unit::create(['property_id' => $property->id, 'code' => 'R101', 'type' => 'room', 'status' => Unit::STATUS_VACANT, 'rent_amount' => 300_000_00, 'rent_currency' => 'TZS', 'billing_cycle' => 'monthly', 'on_marketplace' => true]);
    Tenancy::end();

    $this->get(route('marketplace.room', ['tenant' => 'njiro', 'unit' => $unit->id]))
        ->assertOk()
        ->assertSeeLivewire('public.request-booking')
        ->assertDontSee('Call the owner');
});
