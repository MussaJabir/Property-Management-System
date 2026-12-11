<?php

declare(strict_types=1);

namespace App\Filament\Operator\Pages;

use App\Filament\Operator\Navigation\NavGroup;
use App\Models\Client;
use App\Models\SmsMessage;
use App\Models\SmsSenderName;
use App\Models\SuperAdminUser;
use App\Models\User;
use App\Notifications\SmsSenderNameRequestedNotification;
use App\Services\Sms\SmsAllowance;
use App\Support\RentSms;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

/**
 * SMS for this workspace: the sender name its SMS go out under (and asking
 * for one), and every SMS sent.
 */
class Sms extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleBottomCenterText;

    protected static string|\UnitEnum|null $navigationGroup = NavGroup::SettingsTeam;

    protected static ?int $navigationSort = 85;

    protected static ?string $slug = 'sms';

    protected string $view = 'filament.operator.pages.sms';

    public static function getNavigationLabel(): string
    {
        return __('SMS');
    }

    public function getTitle(): string
    {
        return __('SMS');
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $user->tenant_id) {
            return false;
        }

        app(PermissionRegistrar::class)->setPermissionsTeamId($user->tenant_id);

        return $user->hasAnyRole(['owner', 'manager']);
    }

    public function getSubheading(): string
    {
        $clientId = (string) auth()->user()?->tenant_id;
        $current = SmsSenderName::currentFor($clientId);
        $open = SmsSenderName::openFor($clientId);

        $line = $current !== null
            ? __('Your SMS go out as ":name".', ['name' => $current])
            : __('No SMS go out until your sender name is approved.');

        if ($open !== null) {
            $line .= ' '.__('":name" is :status.', ['name' => $open->name, 'status' => mb_strtolower($open->statusLabel())]);
        }

        $client = Client::find($clientId);
        if ($client !== null) {
            $allowance = app(SmsAllowance::class);
            $line .= ' '.__('This month: :used of :monthly SMS used', ['used' => $allowance->usedThisMonth($client), 'monthly' => $allowance->monthly($client)]);
            if ($client->sms_extra_credits > 0) {
                $line .= ' '.__('(+:extra extra)', ['extra' => $client->sms_extra_credits]);
            }
            $line .= '. '.__('SMS stop when none are left.');
        }

        return $line;
    }

    /** @return array<int, Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('renterSms')
                ->label(__('SMS to renters'))
                ->icon(Heroicon::OutlinedBellAlert)
                ->color('gray')
                ->visible(fn (): bool => self::isOwner())
                ->modalHeading(__('SMS to renters'))
                ->modalDescription(__('Sent from your approved sender name, out of your SMS each month. Rent-due SMS use the same days before as the email reminder (Settings → Billing).'))
                ->fillForm(function (): array {
                    $client = Client::find(auth()->user()?->tenant_id);

                    return collect(RentSms::labels())->mapWithKeys(fn (string $label, string $key): array => [$key => RentSms::enabled($client, $key)])->all();
                })
                ->schema(collect(RentSms::labels())->map(fn (string $label, string $key) => Toggle::make($key)->label($label))->values()->all())
                ->action(function (array $data): void {
                    $client = Client::find(auth()->user()?->tenant_id);
                    if ($client === null) {
                        return;
                    }

                    $settings = $client->settings ?? [];
                    foreach (array_keys(RentSms::labels()) as $key) {
                        $settings[$key] = (bool) ($data[$key] ?? false);
                    }
                    $client->update(['settings' => $settings]);

                    Notification::make()->title(__('Saved'))->success()->send();
                }),

            Action::make('requestSenderName')
                ->label(__('Ask for a sender name'))
                ->icon(Heroicon::OutlinedIdentification)
                ->visible(fn (): bool => self::isOwner() && SmsSenderName::openFor((string) auth()->user()?->tenant_id) === null)
                ->modalHeading(__('Ask for a sender name'))
                ->modalDescription(__('The name your renters see as the sender, e.g. your business name. 3 to 11 letters, numbers or spaces. Approval by the mobile networks usually takes a few days.'))
                ->schema([
                    TextInput::make('name')
                        ->label(__('Sender name'))
                        ->required()
                        ->maxLength(11)
                        ->regex(SmsSenderName::PATTERN)
                        ->validationMessages(['regex' => __('Use 3 to 11 letters, numbers or spaces, starting with a letter.')])
                        ->placeholder('MSHALE'),
                ])
                ->action(function (array $data): void {
                    $user = auth()->user();
                    if (! $user instanceof User || ! $user->tenant_id) {
                        return;
                    }

                    $senderName = SmsSenderName::create([
                        'name' => trim((string) $data['name']),
                        'requested_by_user_id' => $user->id,
                    ]);

                    try {
                        $client = Client::findOrFail($user->tenant_id);
                        NotificationFacade::send(SuperAdminUser::all(), new SmsSenderNameRequestedNotification($senderName, $client));
                    } catch (Throwable $e) {
                        Log::warning('Sender name request email failed', ['error' => $e->getMessage()]);
                    }

                    Notification::make()
                        ->title(__('Request sent'))
                        ->body(__('BJP registers the name and tells you when it is approved.'))
                        ->success()
                        ->send();
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(SmsMessage::query())
            ->defaultSort('created_at', 'desc')
            ->heading(__('SMS sent'))
            ->columns([
                TextColumn::make('created_at')->label(__('When'))->dateTime('d/m/Y H:i')->sortable(),
                TextColumn::make('recipient')->label(__('To')),
                TextColumn::make('body')->label(__('Message'))->limit(80)->wrap(),
                TextColumn::make('parts')->label(__('SMS used')),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => self::statusLabels()[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        SmsMessage::STATUS_DELIVERED => 'success',
                        SmsMessage::STATUS_FAILED, SmsMessage::STATUS_REJECTED => 'danger',
                        default => 'gray',
                    }),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('Status'))->options(self::statusLabels()),
            ])
            ->emptyStateHeading(__('No SMS sent yet'));
    }

    /** @return array<string, string> */
    private static function statusLabels(): array
    {
        return [
            SmsMessage::STATUS_PENDING => __('Sent'),
            SmsMessage::STATUS_DELIVERED => __('Delivered'),
            SmsMessage::STATUS_FAILED => __('Not delivered'),
            SmsMessage::STATUS_REJECTED => __('Rejected'),
            SmsMessage::STATUS_TEST => __('Test'),
        ];
    }

    private static function isOwner(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->hasRole('owner');
    }
}
