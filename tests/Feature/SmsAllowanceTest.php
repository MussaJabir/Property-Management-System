<?php

declare(strict_types=1);

use App\Filament\Admin\Resources\Clients\Pages\ListClients;
use App\Filament\Admin\Widgets\NextSmsBalanceWidget;
use App\Models\Client;
use App\Models\Plan;
use App\Models\SmsMessage;
use App\Models\SmsSenderName;
use App\Models\SuperAdminUser;
use App\Services\Sms\Sms;
use App\Services\Sms\SmsAllowance;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Stancl\Tenancy\Facades\Tenancy;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-11 09:00'));
    config(['services.nextsms.token' => 'test-token', 'services.nextsms.test_mode' => false]);
    Http::fake(['messaging-service.co.tz/api/sms/*' => Http::response(['messages' => [['to' => '255712000111', 'status' => ['groupName' => 'PENDING', 'name' => 'ENROUTE (SENT)'], 'messageId' => '1', 'smsCount' => 1, 'price' => 11]]])]);

    $this->plan = Plan::create(['name' => 'Pro SMS', 'slug' => 'pro-sms', 'price_tzs' => 0, 'billing_period' => 'monthly', 'sms_per_month' => 3]);
    $this->client = Client::create(['slug' => 'allowco', 'name' => 'Allow Co', 'status' => 'active', 'plan_id' => $this->plan->id]);
    SmsSenderName::query()->withoutGlobalScopes()->create(['tenant_id' => $this->client->id, 'name' => 'ALLOWCO'])->approve();
});

afterEach(function () {
    Tenancy::end();
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
});

it('counts SMS parts, plain and with accents', function () {
    expect(SmsAllowance::partsFor(str_repeat('a', 160)))->toBe(1)
        ->and(SmsAllowance::partsFor(str_repeat('a', 161)))->toBe(2)
        ->and(SmsAllowance::partsFor('Habari 😀'))->toBe(1)
        ->and(SmsAllowance::partsFor(str_repeat('ü', 10).str_repeat('😀', 61)))->toBe(2);
});

it('stops sending when the month\'s SMS are used, then uses extra SMS', function () {
    $sms = app(Sms::class);
    $allowance = app(SmsAllowance::class);

    foreach (range(1, 3) as $i) {
        expect($sms->forClient($this->client, '0712000111', "Hello {$i}", 'check'))->toBeTrue();
    }
    expect($allowance->usedThisMonth($this->client))->toBe(3)
        ->and($sms->forClient($this->client, '0712000111', 'One too many', 'check'))->toBeFalse();
    Http::assertSentCount(3);

    $this->client->update(['sms_extra_credits' => 2]);
    expect($sms->forClient($this->client, '0712000111', 'From extra', 'check'))->toBeTrue()
        ->and($this->client->fresh()?->sms_extra_credits)->toBe(1)
        ->and($allowance->remaining($this->client->fresh()))->toBe(1);
});

it('resets the monthly allowance on the 1st, but not extra SMS', function () {
    (new SmsMessage(['tenant_id' => $this->client->id, 'purpose' => 'x', 'sender' => 'ALLOWCO', 'recipient' => '255712000111', 'body' => 'x', 'parts' => 3, 'status' => 'delivered']))->saveQuietly();
    $this->client->update(['sms_extra_credits' => 5]);
    expect(app(SmsAllowance::class)->remaining($this->client))->toBe(5);

    $this->travelTo(Carbon::parse('2027-01-01 08:00'));
    expect(app(SmsAllowance::class)->remaining($this->client->fresh()))->toBe(8);
});

it('does not count rejected or test messages', function () {
    (new SmsMessage(['tenant_id' => $this->client->id, 'purpose' => 'x', 'sender' => 'ALLOWCO', 'recipient' => '1', 'body' => 'x', 'parts' => 2, 'status' => 'rejected']))->saveQuietly();
    (new SmsMessage(['tenant_id' => $this->client->id, 'purpose' => 'x', 'sender' => 'ALLOWCO', 'recipient' => '1', 'body' => 'x', 'parts' => 2, 'status' => 'test', 'is_test' => true]))->saveQuietly();

    expect(app(SmsAllowance::class)->usedThisMonth($this->client))->toBe(0);
});

it('lets super-admins add SMS and see the NextSMS balance', function () {
    Http::fake(['messaging-service.co.tz/api/v2/balance' => Http::response(['sms_balance' => 6000, 'default_balance' => 545, 'display' => '6,000 TZS'])]);
    Cache::forget('nextsms.balance');
    $admin = SuperAdminUser::create(['name' => 'BJP', 'email' => 'admin@allow.test', 'password' => 'password']);
    $this->actingAs($admin, 'super_admin');
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(ListClients::class)->callTableAction('addSms', $this->client, data: ['sms' => 200]);
    expect($this->client->fresh()?->sms_extra_credits)->toBe(200);

    Livewire::test(NextSmsBalanceWidget::class)->assertSee('545 SMS')->assertSee('Top up soon');
});
