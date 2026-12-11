<?php

declare(strict_types=1);

use App\Filament\Operator\Pages\Sms as SmsPage;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Lease;
use App\Models\Location;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Property;
use App\Models\Renter;
use App\Models\SmsMessage;
use App\Models\SmsSenderName;
use App\Models\Unit;
use App\Models\User;
use App\Support\RentSms;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Stancl\Tenancy\Facades\Tenancy;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-11 08:00'));
    Notification::fake();
    $this->withoutDefer();
    config(['services.nextsms.token' => 'test-token', 'services.nextsms.test_mode' => false]);
    Http::fake(['messaging-service.co.tz/*' => Http::response(['messages' => [['to' => '255712000111', 'status' => ['groupName' => 'PENDING', 'name' => 'ENROUTE (SENT)'], 'messageId' => '9', 'smsCount' => 1, 'price' => 11]]])]);

    $plan = Plan::create(['name' => 'SMS Plan', 'slug' => 'sms-plan', 'price_tzs' => 0, 'billing_period' => 'monthly', 'sms_per_month' => 100]);
    $this->client = Client::create(['slug' => 'rentsms', 'name' => 'Kariakoo Homes', 'status' => 'active', 'plan_id' => $plan->id]);
    SmsSenderName::query()->withoutGlobalScopes()->create(['tenant_id' => $this->client->id, 'name' => 'KARIAKOO'])->approve();
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->client->id);
    $this->owner = User::create([
        'tenant_id' => $this->client->id, 'type' => User::TYPE_OPERATOR, 'name' => 'Asha',
        'email' => 'asha@rentsms.test', 'password' => 'secret-password', 'status' => User::STATUS_ACTIVE,
    ]);
    $this->owner->assignRole('owner');
    $this->owner->forceFill(['onboarding_completed_at' => now()])->save();

    tenancy()->initialize($this->client);
    $location = Location::create(['name' => 'Kariakoo', 'region' => 'Dar es Salaam', 'district' => 'Ilala']);
    $property = Property::create(['location_id' => $location->id, 'name' => 'Kariakoo Heights', 'status' => 'active']);
    $unit = Unit::create(['property_id' => $property->id, 'code' => 'A1', 'status' => Unit::STATUS_OCCUPIED, 'rent_amount' => 300_000_00, 'rent_currency' => 'TZS', 'billing_cycle' => 'monthly']);
    $renter = Renter::create(['type' => Renter::TYPE_INDIVIDUAL, 'full_name' => 'Neema Juma', 'phone' => '+255712000111']);
    $this->lease = Lease::create([
        'unit_id' => $unit->id, 'renter_id' => $renter->id, 'status' => Lease::STATUS_ACTIVE,
        'start_date' => '2026-01-01', 'rent_amount' => 300_000_00, 'deposit_amount' => 0,
        'currency' => 'TZS', 'billing_cycle' => 'monthly', 'payment_due_day' => 5,
    ]);
});

afterEach(function () {
    Tenancy::end();
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
});

function rentSmsInvoice(string $due): Invoice
{
    $invoice = Invoice::create(['lease_id' => test()->lease->id, 'status' => Invoice::STATUS_DRAFT, 'currency' => 'TZS', 'billing_period_start' => '2026-12-01', 'billing_period_end' => '2026-12-31', 'due_date' => $due]);
    $invoice->items()->create(['description' => 'Rent', 'type' => 'rent', 'quantity' => 1, 'unit_price' => 300_000_00]);
    $invoice->refresh()->issue();

    return $invoice->fresh();
}

function turnOn(string ...$kinds): void
{
    $client = test()->client->fresh();
    $settings = $client->settings ?? [];
    foreach ($kinds as $kind) {
        $settings[$kind] = true;
    }
    $client->update(['settings' => $settings]);
}

it('sends nothing by SMS until the workspace switches it on', function () {
    rentSmsInvoice('2026-12-13');
    Tenancy::end();
    $this->artisan('billing:remind-due')->assertSuccessful();

    tenancy()->initialize($this->client);
    rentSmsInvoice('2026-12-01')->markOverdueIfDue();

    Http::assertNothingSent();
});

it('texts the renter before rent is due, even without an email', function () {
    turnOn(RentSms::DUE);
    $invoice = rentSmsInvoice('2026-12-13');
    Tenancy::end();

    $this->artisan('billing:remind-due')->assertSuccessful();

    Http::assertSent(fn (Request $sent): bool => $sent['from'] === 'KARIAKOO'
        && $sent['to'] === '255712000111'
        && str_contains((string) $sent['text'], 'is due on 13/12/2026'));
    tenancy()->initialize($this->client);
    expect($invoice->fresh()?->due_reminder_sent_at)->not->toBeNull()
        ->and(SmsMessage::query()->sole()->purpose)->toBe('rent_due');
});

it('texts the renter when rent becomes overdue', function () {
    turnOn(RentSms::OVERDUE);
    rentSmsInvoice('2026-12-01')->markOverdueIfDue();

    Http::assertSent(fn (Request $sent): bool => str_contains((string) $sent['text'], 'is now overdue'));
});

it('texts the renter when a payment is recorded', function () {
    turnOn(RentSms::PAYMENT);
    $invoice = rentSmsInvoice('2026-12-13');

    Payment::create(['invoice_id' => $invoice->id, 'amount' => 300_000_00, 'currency' => 'TZS', 'payment_date' => today()->toDateString(), 'method' => Payment::METHOD_CASH, 'status' => Payment::STATUS_COMPLETED]);

    Http::assertSent(fn (Request $sent): bool => str_contains((string) $sent['text'], 'we received TZS 300,000')
        && str_contains((string) $sent['text'], 'Receipt RCP-'));
});

it('lets the owner switch renter SMS on from the SMS page', function () {
    $this->actingAs($this->owner, 'web');
    Filament::setCurrentPanel(Filament::getPanel('operator'));

    Livewire::test(SmsPage::class)
        ->callAction('renterSms', data: [RentSms::DUE => true, RentSms::OVERDUE => false, RentSms::PAYMENT => true])
        ->assertHasNoActionErrors();

    $client = $this->client->fresh();
    expect(RentSms::enabled($client, RentSms::DUE))->toBeTrue()
        ->and(RentSms::enabled($client, RentSms::OVERDUE))->toBeFalse()
        ->and(RentSms::enabled($client, RentSms::PAYMENT))->toBeTrue();
});
