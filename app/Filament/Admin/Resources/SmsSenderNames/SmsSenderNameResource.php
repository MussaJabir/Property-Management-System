<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\SmsSenderNames;

use App\Filament\Admin\Resources\SmsSenderNames\Pages\ListSmsSenderNames;
use App\Models\SmsSenderName;
use App\Models\User;
use App\Notifications\SmsSenderNameDecidedNotification;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

/**
 * Sender names clients asked for. Register each in NextSMS (Customer Profile
 * → Sender Names), then move it here: registered → approved or rejected, as
 * NextSMS shows it. Approving makes it the client's sender name.
 */
class SmsSenderNameResource extends Resource
{
    protected static ?string $model = SmsSenderName::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleBottomCenterText;

    protected static ?string $navigationLabel = 'SMS sender names';

    protected static ?string $modelLabel = 'Sender name';

    protected static ?string $pluralModelLabel = 'SMS sender names';

    protected static string|\UnitEnum|null $navigationGroup = 'Platform';

    protected static ?int $navigationSort = 35;

    public static function getNavigationBadge(): ?string
    {
        $open = SmsSenderName::query()->withoutGlobalScopes()->where('status', SmsSenderName::STATUS_REQUESTED)->count();

        return $open > 0 ? (string) $open : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->withoutGlobalScopes()->with(['client', 'requestedBy']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('Asked')->dateTime('d/m/Y H:i')->sortable(),
                TextColumn::make('client.name')->label('Client')->searchable(),
                TextColumn::make('name')->label('Sender name')->weight('semibold')->copyable()->searchable(),
                TextColumn::make('requestedBy.name')->label('Asked by')->placeholder('—'),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => SmsSenderName::statusLabels()[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        SmsSenderName::STATUS_REQUESTED => 'warning',
                        SmsSenderName::STATUS_PENDING => 'info',
                        SmsSenderName::STATUS_APPROVED => 'success',
                        default => 'danger',
                    })
                    ->description(fn (SmsSenderName $record): ?string => $record->is_current ? 'In use' : $record->rejection_reason),
            ])
            ->filters([
                SelectFilter::make('status')->options(SmsSenderName::statusLabels()),
            ])
            ->recordActions([
                Action::make('registered')
                    ->label('Registered in NextSMS')
                    ->icon(Heroicon::OutlinedPaperAirplane)
                    ->color('info')
                    ->visible(fn (SmsSenderName $record): bool => $record->status === SmsSenderName::STATUS_REQUESTED)
                    ->requiresConfirmation()
                    ->modalDescription('You added this name under BJP in NextSMS → Customer Profile → Sender Names. It now waits for the mobile networks.')
                    ->action(function (SmsSenderName $record): void {
                        $record->markPending();
                        Notification::make()->title('Marked as waiting for the networks')->success()->send();
                    }),
                Action::make('approve')
                    ->label('Approved')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->visible(fn (SmsSenderName $record): bool => $record->isOpen())
                    ->requiresConfirmation()
                    ->modalDescription('NextSMS shows this name as Approved. The client\'s SMS go out under it from now on.')
                    ->action(function (SmsSenderName $record): void {
                        $record->approve();
                        self::tellClient($record);
                        Notification::make()->title('Approved: the client can send SMS')->success()->send();
                    }),
                Action::make('reject')
                    ->label('Rejected')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->visible(fn (SmsSenderName $record): bool => $record->isOpen())
                    ->schema([
                        Textarea::make('reason')->label('Reason, as NextSMS gives it')->required()->rows(2)->maxLength(500),
                    ])
                    ->action(function (array $data, SmsSenderName $record): void {
                        $record->reject((string) $data['reason']);
                        self::tellClient($record);
                        Notification::make()->title('Rejected: the client was told why')->success()->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSmsSenderNames::route('/'),
        ];
    }

    /** Email and bell the client's owners about the outcome. */
    private static function tellClient(SmsSenderName $record): void
    {
        try {
            app(PermissionRegistrar::class)->setPermissionsTeamId($record->tenant_id);
            User::query()
                ->where('tenant_id', $record->tenant_id)
                ->where('type', User::TYPE_OPERATOR)
                ->where('status', User::STATUS_ACTIVE)
                ->get()
                ->filter(fn (User $user): bool => $user->hasRole('owner'))
                ->each(fn (User $user) => $user->notify(new SmsSenderNameDecidedNotification($record)));
        } catch (Throwable $e) {
            Log::warning('Sender name outcome email failed', ['error' => $e->getMessage()]);
        } finally {
            app(PermissionRegistrar::class)->setPermissionsTeamId(null);
        }
    }
}
