<?php

declare(strict_types=1);

use App\Filament\Auth\Login;
use App\Livewire\Kupanga\ListYourHouse;
use App\Models\Client;
use App\Models\Plan;
use App\Models\User;
use App\Services\Kupanga\OwnerSignup;
use App\Services\Sms\Sms;
use Database\Seeders\PlanSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

/*
| Kupanga Tanzania "List your house": phone code → free workspace on the
| Listing plan → signed in with the phone.
*/

beforeEach(function () {
    $this->seed(PlanSeeder::class);

    // Capture the texted code instead of calling NextSMS.
    $this->texts = [];
    $this->mock(Sms::class, function ($mock): void {
        $mock->shouldReceive('platform')->andReturnUsing(function (string $to, string $text): bool {
            $this->texts[] = ['to' => $to, 'text' => $text];

            return true;
        });
    });
});

afterEach(fn () => tenancy()->end());

function lastCode(array $texts): string
{
    preg_match('/\d{6}/', end($texts)['text'], $m);

    return $m[0];
}

it('shows the sign-up page on the main site', function () {
    $this->get('/list-your-house')->assertOk()->assertSee('List your house for free');
});

it('signs an owner up with a phone code and lands them on their dashboard', function () {
    $page = Livewire::test(ListYourHouse::class)
        ->set('name', 'Juma Mrisho')
        ->set('phone', '0712 345 678')
        ->set('owns', true)
        ->call('sendCode')
        ->assertHasNoErrors()
        ->assertSet('step', 'code')
        ->assertSet('e164', '+255712345678');

    expect($this->texts)->toHaveCount(1)
        ->and($this->texts[0]['to'])->toBe('+255712345678');

    $page->set('code', lastCode($this->texts))
        ->set('password', 'nyumba-yangu')
        ->set('password_confirmation', 'nyumba-yangu')
        ->call('create')
        ->assertHasNoErrors()
        ->assertRedirect(route('filament.operator.pages.dashboard'));

    $user = User::query()->where('phone', '+255712345678')->firstOrFail();
    $client = Client::query()->findOrFail($user->tenant_id);

    expect($client->source)->toBe(Client::SOURCE_KUPANGA)
        ->and($client->plan?->slug)->toBe(Plan::LISTING_SLUG)
        ->and($client->status)->toBe('active')
        ->and($client->name)->toBe('Juma Mrisho')
        ->and($client->slug)->toStartWith('juma-mrisho-')
        ->and($user->type)->toBe(User::TYPE_OPERATOR)
        ->and($user->email)->toBeNull()
        ->and($user->phone_verified_at)->not->toBeNull()
        ->and(auth('web')->id())->toBe($user->id);

    app(PermissionRegistrar::class)->setPermissionsTeamId($client->id);
    expect($user->fresh()->hasRole('owner'))->toBeTrue();
});

it('keeps the Listing plan off the pricing page', function () {
    expect(Plan::publicCatalogue()->pluck('slug'))->not->toContain(Plan::LISTING_SLUG);
});

it('asks the person to confirm they own the house', function () {
    Livewire::test(ListYourHouse::class)
        ->set('name', 'Juma Mrisho')
        ->set('phone', '0712345678')
        ->call('sendCode')
        ->assertHasErrors(['owns'])
        ->assertSet('step', 'details');

    expect($this->texts)->toBeEmpty();
});

it('accepts Tanzanian numbers only', function () {
    Livewire::test(ListYourHouse::class)
        ->set('name', 'Wanjiru')
        ->set('phone', '+254712345678')
        ->set('owns', true)
        ->call('sendCode')
        ->assertHasErrors(['phone']);

    expect(OwnerSignup::normalisePhone('712345678'))->toBe('+255712345678')
        ->and(OwnerSignup::normalisePhone('12345'))->toBeNull()
        ->and($this->texts)->toBeEmpty();
});

it('allows one account per phone number', function () {
    $client = Client::create(['slug' => 'acme', 'name' => 'Acme', 'status' => 'active']);
    User::create([
        'tenant_id' => $client->id, 'type' => User::TYPE_OPERATOR, 'name' => 'Staff',
        'email' => 'staff@acme.local', 'phone' => '+255712345678', 'password' => 'password', 'status' => 'active',
    ]);

    Livewire::test(ListYourHouse::class)
        ->set('name', 'Juma Mrisho')
        ->set('phone', '0712345678')
        ->set('owns', true)
        ->call('sendCode')
        ->assertHasErrors(['phone']);

    expect($this->texts)->toBeEmpty();
});

it('sends nothing when the hidden bot field is filled', function () {
    Livewire::test(ListYourHouse::class)
        ->set('name', 'Bot Bot')
        ->set('phone', '0712345678')
        ->set('owns', true)
        ->set('website', 'http://spam.example')
        ->call('sendCode')
        ->assertSet('step', 'code');

    expect($this->texts)->toBeEmpty();
});

it('limits codes per phone number', function () {
    $signup = app(OwnerSignup::class);

    foreach (range(1, OwnerSignup::CODES_PER_PHONE) as $i) {
        expect($signup->sendCode('+255712345678', '10.0.0.'.$i))->toBeTrue();
    }

    expect($signup->sendCode('+255712345678', '10.0.0.99'))->toBeFalse()
        ->and($this->texts)->toHaveCount(OwnerSignup::CODES_PER_PHONE);

    RateLimiter::clear('kupanga-code:phone:+255712345678');
});

it('throws a code away after too many wrong guesses', function () {
    $signup = app(OwnerSignup::class);
    $signup->sendCode('+255712345678', '10.0.0.1');
    $code = lastCode($this->texts);
    $wrong = $code === '000000' ? '111111' : '000000';

    foreach (range(1, OwnerSignup::MAX_CODE_ATTEMPTS) as $i) {
        expect($signup->checkCode('+255712345678', $wrong))->toBeFalse();
    }

    expect($signup->checkCode('+255712345678', $code))->toBeFalse();
});

it('rejects a wrong code without creating anything', function () {
    Livewire::test(ListYourHouse::class)
        ->set('name', 'Juma Mrisho')
        ->set('phone', '0712345678')
        ->set('owns', true)
        ->call('sendCode')
        ->set('code', lastCode($this->texts) === '000000' ? '111111' : '000000')
        ->set('password', 'nyumba-yangu')
        ->set('password_confirmation', 'nyumba-yangu')
        ->call('create')
        ->assertHasErrors(['code']);

    expect(Client::query()->where('source', Client::SOURCE_KUPANGA)->exists())->toBeFalse();
});

it('lets an owner sign in to the dashboard with their phone number', function () {
    $user = app(OwnerSignup::class)->createOwner('Juma Mrisho', '+255712345678', 'nyumba-yangu');
    auth('web')->logout();

    Filament::setCurrentPanel(Filament::getPanel('operator'));

    Livewire::test(Login::class)
        ->fillForm(['email' => '0712 345 678', 'password' => 'nyumba-yangu'])
        ->call('authenticate')
        ->assertHasNoFormErrors();

    expect(auth('web')->id())->toBe($user->id);
});

it('rejects a phone sign-in with the wrong password', function () {
    app(OwnerSignup::class)->createOwner('Juma Mrisho', '+255712345678', 'nyumba-yangu');

    Filament::setCurrentPanel(Filament::getPanel('operator'));

    Livewire::test(Login::class)
        ->fillForm(['email' => '0712345678', 'password' => 'wrong-password'])
        ->call('authenticate')
        ->assertHasFormErrors(['email']);

    expect(auth('web')->check())->toBeFalse();
});
