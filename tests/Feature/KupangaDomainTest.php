<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\Location;
use App\Models\Plan;
use App\Models\Property;
use App\Models\SystemSetting;
use App\Models\Unit;
use App\Services\Marketplace\ListingSearch;
use App\Support\Kupanga;
use Database\Seeders\PlanSeeder;
use Illuminate\Support\Env;
use Stancl\Tenancy\Facades\Tenancy;

/*
| Kupanga Tanzania: house search on its own host (KUPANGA_DOMAIN).
| Routes are registered at boot, so each test boots the app again with the
| host set, then restores the environment afterwards. The env repository is
| reset first: otherwise a KUPANGA_DOMAIN= line in .env (CI copies
| .env.example) would overwrite the test's value on the second boot.
*/

beforeEach(function () {
    Env::enablePutenv();
    putenv('KUPANGA_DOMAIN=kupanga.test');
    $_ENV['KUPANGA_DOMAIN'] = $_SERVER['KUPANGA_DOMAIN'] = 'kupanga.test';

    $this->refreshApplication();
    $this->setUpTraits();

    $this->seed(PlanSeeder::class);
    $this->main = rtrim((string) config('app.url'), '/');
});

afterEach(function () {
    Tenancy::end();
    putenv('KUPANGA_DOMAIN');
    unset($_ENV['KUPANGA_DOMAIN'], $_SERVER['KUPANGA_DOMAIN']);
    Env::enablePutenv();
});

/** One active client on Pro with a listed vacant room. */
function kupangaRoom(bool $demo = false): Unit
{
    $client = Client::create([
        'slug' => 'njiro', 'name' => 'Njiro Homes', 'status' => 'active', 'is_demo' => $demo,
        'contact_phone' => '+255712000111', 'plan_id' => Plan::query()->where('slug', 'pro')->value('id'),
    ]);
    tenancy()->initialize($client);

    $property = Property::create([
        'location_id' => Location::create(['name' => 'Njiro', 'district' => 'Arusha City', 'region' => 'Arusha'])->id,
        'name' => 'Njiro Court', 'status' => 'active',
    ]);
    $unit = Unit::create([
        'property_id' => $property->id, 'code' => 'R101', 'type' => 'room', 'status' => Unit::STATUS_VACANT,
        'rent_amount' => 300_000_00, 'rent_currency' => 'TZS', 'billing_cycle' => 'monthly', 'on_marketplace' => true,
    ]);

    Tenancy::end();

    return $unit;
}

it('opens house search at the root of the Kupanga host, in Swahili first', function () {
    kupangaRoom();

    $this->get('http://kupanga.test/')
        ->assertOk()
        ->assertSee('Kupanga')
        ->assertSee('Tafuta chumba au nyumba ya kupanga')
        ->assertSee('R101');
});

it('keeps the landing page at the root of the main site', function () {
    $this->get('http://localhost/')
        ->assertOk()
        ->assertDontSee('Tafuta chumba au nyumba ya kupanga');
});

it('forwards old /browse links to the Kupanga host', function () {
    $unit = kupangaRoom();

    $this->get('http://localhost/browse?q=Arusha')
        ->assertStatus(301)
        ->assertRedirect('http://kupanga.test?q=Arusha');

    $this->get('http://localhost/browse/njiro/'.$unit->id)
        ->assertStatus(301)
        ->assertRedirect('http://kupanga.test/browse/njiro/'.$unit->id);

    $this->get('http://kupanga.test/browse')->assertRedirect('http://kupanga.test');
});

it('opens a listed room on the Kupanga host inside its workspace', function () {
    $unit = kupangaRoom();

    // Links point at the Kupanga host (the dev port is kept in local runs).
    $link = route('marketplace.room', ['tenant' => 'njiro', 'unit' => $unit->id]);
    expect(parse_url($link, PHP_URL_HOST))->toBe('kupanga.test')
        ->and(parse_url($link, PHP_URL_PATH))->toBe('/browse/njiro/'.$unit->id);

    $this->get('http://kupanga.test/browse/njiro/'.$unit->id)
        ->assertOk()
        ->assertSee('R101 · Njiro Court')
        ->assertSee('<meta property="og:site_name" content="Kupanga Tanzania">', false)
        ->assertSeeLivewire('public.request-booking');
});

it('sends other addresses on the Kupanga host to the main site', function () {
    $this->get('http://kupanga.test/manage/login?x=1')->assertRedirect($this->main.'/manage/login?x=1');
    $this->get('http://kupanga.test/njiro/units')->assertRedirect($this->main.'/njiro/units');

    expect(Kupanga::mainUrl())->toBe($this->main)
        ->and(Kupanga::mainUrl('/manage'))->toBe($this->main.'/manage');
});

it('hides demo houses by default once Kupanga is live, with the admin switch still in charge', function () {
    kupangaRoom(demo: true);

    expect(ListingSearch::demoHidden())->toBeTrue();
    $this->get('http://kupanga.test/')->assertOk()->assertDontSee('R101');

    SystemSetting::put(ListingSearch::HIDE_DEMO_SETTING, false);

    expect(ListingSearch::demoHidden())->toBeFalse();
});
