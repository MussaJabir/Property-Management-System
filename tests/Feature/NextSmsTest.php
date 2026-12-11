<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\SmsMessage;
use App\Services\Admin\OperatorProvisioner;
use App\Services\Sms\NextSmsClient;
use App\Services\Sms\Sms;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\PermissionRegistrar;
use Stancl\Tenancy\Facades\Tenancy;

beforeEach(function () {
    $this->client = Client::create(['slug' => 'smsco', 'name' => 'SMS Co.', 'status' => 'active']);
    config([
        'services.nextsms.token' => 'test-token',
        'services.nextsms.base_url' => 'https://messaging-service.co.tz',
        'services.nextsms.platform_sender' => 'BJP TECH',
        'services.nextsms.test_mode' => false,
        'services.nextsms.callback_secret' => 'cb-secret',
    ]);
});

afterEach(function () {
    Tenancy::end();
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
});

function nextSmsAccepts(string $to = '255712000111', int $parts = 1): void
{
    // The raw body keeps messageId as a 64-bit number, as NextSMS sends it.
    Http::fake(['messaging-service.co.tz/*' => Http::response(
        '{"messages":[{"to":"'.$to.'","status":{"groupId":18,"groupName":"PENDING","id":51,"name":"ENROUTE (SENT)"},"messageId":7391827364512378881,"message":"x","smsCount":'.$parts.',"price":11}]}',
        200,
        ['Content-Type' => 'application/json'],
    )]);
}

it('sends the staff activation link from BJP\'s sender and logs it', function () {
    nextSmsAccepts();
    Notification::fake();

    app(OperatorProvisioner::class)->provision($this->client, 'Op', 'op@smsco.test', 'manager', '+255712000111');

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/sms/v2/text/single')
        && $request['from'] === 'BJP TECH'
        && $request['to'] === '255712000111'
        && str_contains((string) $request['text'], '/staff/activate/')
        && $request->hasHeader('Authorization', 'Bearer test-token'));

    $log = SmsMessage::query()->withoutGlobalScopes()->sole();
    expect($log->tenant_id)->toBeNull()
        ->and($log->purpose)->toBe('operator_activation')
        ->and($log->provider_message_id)->toBe('7391827364512378881')
        ->and($log->status)->toBe('pending')
        ->and($log->price)->toBe('11.00');
});

it('uses the free test endpoint in test mode', function () {
    config(['services.nextsms.test_mode' => true]);
    nextSmsAccepts();

    expect(app(Sms::class)->platform('0712000111', 'Hello', 'check'))->toBeTrue();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/sms/v2/test/text/single'));
    expect(SmsMessage::query()->withoutGlobalScopes()->sole()->status)->toBe('test');
});

it('sends nothing without a token, and nothing for a client without an approved sender', function () {
    nextSmsAccepts();
    expect(app(Sms::class)->forClient($this->client, '0712000111', 'Hi', 'portal_invite'))->toBeFalse();

    config(['services.nextsms.token' => null]);
    expect(app(Sms::class)->platform('0712000111', 'Hi', 'check'))->toBeFalse();

    Http::assertNothingSent();
});

it('logs a number NextSMS rejects without counting it as sent', function () {
    Http::fake(['messaging-service.co.tz/*' => Http::response(['messages' => [['to' => '255700000000', 'status' => ['groupName' => 'REJECTED', 'name' => 'REJECTED_DESTINATION']]]])]);

    expect(app(Sms::class)->platform('255700000000', 'Hi', 'check'))->toBeFalse();
    expect(SmsMessage::query()->withoutGlobalScopes()->sole()->status)->toBe('rejected');
});

it('normalises phone numbers for NextSMS', function () {
    expect(NextSmsClient::msisdn('+255 712 345 678'))->toBe('255712345678')
        ->and(NextSmsClient::msisdn('0712345678'))->toBe('255712345678')
        ->and(NextSmsClient::msisdn('255712345678'))->toBe('255712345678');
});

it('records delivery from the callback, only with the right secret', function () {
    nextSmsAccepts();
    app(Sms::class)->platform('0712000111', 'Hi', 'check');

    $this->postJson('/webhooks/nextsms/wrong', ['messageId' => '7391827364512378881'])->assertNotFound();

    $this->call('POST', '/webhooks/nextsms/cb-secret', [], [], [], ['CONTENT_TYPE' => 'application/json'],
        '{"results":[{"messageId":7391827364512378881,"status":{"groupName":"DELIVERED","name":"DELIVERED"},"doneAt":"2026-12-11 10:15:07"}]}')
        ->assertOk()
        ->assertJson(['applied' => 1]);

    $log = SmsMessage::query()->withoutGlobalScopes()->sole();
    expect($log->status)->toBe('delivered')
        ->and($log->delivered_at?->format('H:i'))->toBe('10:15');
});

it('checks delivery of its own messages by ID, never the shared report inbox', function () {
    (new SmsMessage(['purpose' => 'check', 'sender' => 'BJP TECH', 'recipient' => '255712000111', 'body' => 'Hi', 'provider_message_id' => '7391827364512378881', 'status' => 'pending']))->saveQuietly();
    (new SmsMessage(['purpose' => 'check', 'sender' => 'BJP TECH', 'recipient' => '255712000222', 'body' => 'Old', 'provider_message_id' => '111', 'status' => 'pending']))
        ->forceFill(['created_at' => now()->subDays(5)])->saveQuietly();

    Http::fake(['messaging-service.co.tz/api/v2/reports*' => Http::response(
        '{"results":[{"messageId":7391827364512378881,"status":{"groupName":"UNDELIVERABLE","name":"UNDELIVERABLE"}}]}', 200, ['Content-Type' => 'application/json'],
    )]);

    $this->artisan('sms:fetch-reports')->assertSuccessful();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'messageId=7391827364512378881'));
    expect(SmsMessage::query()->withoutGlobalScopes()->where('provider_message_id', '7391827364512378881')->sole()->status)->toBe('failed');
});

it('does not check delivery in test mode', function () {
    config(['services.nextsms.test_mode' => true]);
    (new SmsMessage(['purpose' => 'check', 'sender' => 'BJP TECH', 'recipient' => '1', 'body' => 'Hi', 'provider_message_id' => '5', 'status' => 'pending']))->saveQuietly();
    Http::fake();

    $this->artisan('sms:fetch-reports')->assertSuccessful();

    Http::assertNothingSent();
});
