<?php

declare(strict_types=1);

use App\Filament\Admin\Resources\SmsSenderNames\Pages\ListSmsSenderNames;
use App\Filament\Operator\Pages\Sms as SmsPage;
use App\Models\Client;
use App\Models\SmsMessage;
use App\Models\SmsSenderName;
use App\Models\SuperAdminUser;
use App\Models\User;
use App\Notifications\SmsSenderNameDecidedNotification;
use App\Notifications\SmsSenderNameRequestedNotification;
use App\Services\Sms\Sms;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Stancl\Tenancy\Facades\Tenancy;

beforeEach(function () {
    Notification::fake();
    config(['services.nextsms.token' => 'test-token', 'services.nextsms.test_mode' => false]);
    Http::fake(['messaging-service.co.tz/*' => Http::response(['messages' => [['to' => '255712000111', 'status' => ['groupName' => 'PENDING', 'name' => 'ENROUTE (SENT)'], 'messageId' => '1', 'smsCount' => 1, 'price' => 11]]])]);

    $this->client = Client::create(['slug' => 'senderco', 'name' => 'Sender Co', 'status' => 'active']);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->client->id);
    $this->owner = User::create([
        'tenant_id' => $this->client->id, 'type' => User::TYPE_OPERATOR, 'name' => 'Asha',
        'email' => 'asha@sender.test', 'password' => 'secret-password', 'status' => User::STATUS_ACTIVE,
    ]);
    $this->owner->assignRole('owner');
    $this->owner->forceFill(['onboarding_completed_at' => now()])->save();
    $this->admin = SuperAdminUser::create(['name' => 'BJP', 'email' => 'admin@bjp.test', 'password' => 'password']);
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
});

afterEach(function () {
    Tenancy::end();
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
});

function asSenderOwner(): void
{
    test()->actingAs(test()->owner, 'web');
    tenancy()->initialize(test()->client);
    app(PermissionRegistrar::class)->setPermissionsTeamId(test()->client->id);
    Filament::setCurrentPanel(Filament::getPanel('operator'));
}

function asBjpAdmin(): void
{
    Tenancy::end();
    test()->actingAs(test()->admin, 'super_admin');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
}

it('lets the owner ask for a sender name and tells BJP', function () {
    asSenderOwner();

    Livewire::test(SmsPage::class)
        ->assertSee('No SMS go out until your sender name is approved.')
        ->callAction('requestSenderName', data: ['name' => 'x!'])
        ->assertHasActionErrors(['name']);

    Livewire::test(SmsPage::class)
        ->callAction('requestSenderName', data: ['name' => 'SENDERCO'])
        ->assertHasNoActionErrors();

    $request = SmsSenderName::query()->withoutGlobalScopes()->sole();
    expect($request->tenant_id)->toBe($this->client->id)
        ->and($request->status)->toBe('requested')
        ->and($request->requested_by_user_id)->toBe($this->owner->id);

    Notification::assertSentTo($this->admin, SmsSenderNameRequestedNotification::class);

    // One open request at a time.
    Livewire::test(SmsPage::class)->assertActionHidden('requestSenderName')->assertSee('"SENDERCO" is requested.');
});

it('sends no client SMS until BJP approves the name, then uses it', function () {
    $request = SmsSenderName::query()->withoutGlobalScopes()->create(['tenant_id' => $this->client->id, 'name' => 'SENDERCO']);
    $this->client->update(['sms_extra_credits' => 10]);
    $sms = app(Sms::class);

    expect($sms->forClient($this->client, '0712000111', 'Hello', 'portal_invite'))->toBeFalse();
    Http::assertNothingSent();

    asBjpAdmin();
    Livewire::test(ListSmsSenderNames::class)
        ->assertSee('SENDERCO')
        ->callTableAction('registered', $request)
        ->callTableAction('approve', $request);

    expect($request->fresh()?->status)->toBe('approved')
        ->and($request->fresh()?->is_current)->toBeTrue();
    Notification::assertSentTo($this->owner, SmsSenderNameDecidedNotification::class);

    expect($sms->forClient($this->client, '0712000111', 'Hello', 'portal_invite'))->toBeTrue();
    Http::assertSent(fn (Request $sent): bool => $sent['from'] === 'SENDERCO');
    expect(SmsMessage::query()->withoutGlobalScopes()->sole()->tenant_id)->toBe($this->client->id);
});

it('records a rejection with its reason and lets the client ask again', function () {
    $request = SmsSenderName::query()->withoutGlobalScopes()->create(['tenant_id' => $this->client->id, 'name' => 'BANKX']);

    asBjpAdmin();
    Livewire::test(ListSmsSenderNames::class)
        ->callTableAction('reject', $request, data: ['reason' => 'Looks like a bank name']);

    expect($request->fresh()?->status)->toBe('rejected')
        ->and($request->fresh()?->rejection_reason)->toBe('Looks like a bank name')
        ->and(SmsSenderName::openFor($this->client->id))->toBeNull();

    asSenderOwner();
    Livewire::test(SmsPage::class)->assertActionVisible('requestSenderName');
});

it('switches to a newly approved name and keeps one name in use', function () {
    $old = SmsSenderName::query()->withoutGlobalScopes()->create(['tenant_id' => $this->client->id, 'name' => 'OLDNAME']);
    $old->approve();
    $new = SmsSenderName::query()->withoutGlobalScopes()->create(['tenant_id' => $this->client->id, 'name' => 'NEWNAME']);
    $new->approve();

    expect(SmsSenderName::currentFor($this->client->id))->toBe('NEWNAME')
        ->and($old->fresh()?->is_current)->toBeFalse();
});

it('shows each workspace only its own SMS', function () {
    (new SmsMessage(['tenant_id' => $this->client->id, 'purpose' => 'x', 'sender' => 'SENDERCO', 'recipient' => '255712000111', 'body' => 'Ours', 'status' => 'pending']))->saveQuietly();
    $other = Client::create(['slug' => 'othersender', 'name' => 'Other', 'status' => 'active']);
    (new SmsMessage(['tenant_id' => $other->id, 'purpose' => 'x', 'sender' => 'OTHER', 'recipient' => '255712000222', 'body' => 'Theirs', 'status' => 'pending']))->saveQuietly();

    asSenderOwner();
    Livewire::test(SmsPage::class)->assertSee('Ours')->assertDontSee('Theirs');
});
