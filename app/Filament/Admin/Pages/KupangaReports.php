<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use App\Models\Client;
use App\Models\ListingReport;
use App\Models\Unit;
use App\Services\Kupanga\BlockOwner;
use App\Services\Kupanga\ListingReview;
use App\Support\ListingOnly;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Reports from renters about houses on Kupanga Tanzania: fake, a broker,
 * already rented. Staff hide the house, block the owner, or dismiss.
 */
class KupangaReports extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFlag;

    protected static string|\UnitEnum|null $navigationGroup = 'Platform';

    protected static ?int $navigationSort = 11;

    protected static ?string $title = 'Kupanga reports';

    protected static ?string $slug = 'kupanga-reports';

    protected string $view = 'filament.admin.pages.marketplace';

    /** @var array<string, string> */
    public const REASONS = [
        ListingReport::REASON_FAKE => 'Fake / wrong photos',
        ListingReport::REASON_BROKER => 'Broker (dalali)',
        ListingReport::REASON_RENTED => 'Already rented',
        ListingReport::REASON_OTHER => 'Other',
    ];

    public static function getNavigationBadge(): ?string
    {
        $new = ListingReport::query()->where('status', ListingReport::STATUS_NEW)->count();

        return $new > 0 ? (string) $new : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => ListingReport::query()->with(['unit.property.location', 'client.plan']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('reason')
                    ->label('Report')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => self::REASONS[$state] ?? $state)
                    ->color(fn (string $state): string => $state === ListingReport::REASON_RENTED ? 'gray' : 'danger')
                    ->description(fn (ListingReport $record): ?string => $record->note)
                    ->wrap(),
                TextColumn::make('unit.code')
                    ->label('House')
                    ->description(fn (ListingReport $record): ?string => $record->unit?->property?->location?->name)
                    ->url(fn (ListingReport $record): ?string => $record->unit && $record->client
                        ? route('marketplace.room', ['tenant' => $record->client->slug, 'unit' => $record->unit_id])
                        : null, shouldOpenInNewTab: true),
                TextColumn::make('client.name')
                    ->label('Owner')
                    ->description(fn (ListingReport $record): ?string => $record->client?->contact_phone),
                TextColumn::make('reporter_phone')
                    ->label('Reported by')
                    ->placeholder('Anonymous'),
                TextColumn::make('created_at')
                    ->label('When')
                    ->since()
                    ->sortable(),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (string $state): string => $state === ListingReport::STATUS_NEW ? 'warning' : 'gray'),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options([ListingReport::STATUS_NEW => 'New', ListingReport::STATUS_HANDLED => 'Handled'])
                    ->default(ListingReport::STATUS_NEW),
            ])
            ->recordActions([
                Action::make('hide')
                    ->label('Hide house')
                    ->icon(Heroicon::OutlinedEyeSlash)
                    ->color('warning')
                    ->visible(fn (ListingReport $record): bool => $record->unit instanceof Unit && $record->unit->review_status !== Unit::REVIEW_REJECTED)
                    ->modalHeading('Take this house off Kupanga')
                    ->modalDescription('The owner gets this reason by SMS and can fix the house and send it again for review.')
                    ->schema([
                        Textarea::make('reason')
                            ->label('Reason (the owner reads this)')
                            ->default(fn (ListingReport $record): string => self::REASONS[$record->reason] ?? '')
                            ->required()
                            ->maxLength(300),
                    ])
                    ->action(function (ListingReport $record, array $data): void {
                        /** @var Unit $unit */
                        $unit = $record->unit;
                        app(ListingReview::class)->reject($unit, (string) $data['reason']);
                        $this->handled($record);
                        Notification::make()->success()->title('House hidden, owner told by SMS')->send();
                    }),
                Action::make('block')
                    ->label('Block owner')
                    ->icon(Heroicon::OutlinedNoSymbol)
                    ->color('danger')
                    ->visible(fn (ListingReport $record): bool => $record->client instanceof Client
                        && ListingOnly::client($record->client)
                        && ! $record->client->isSuspended())
                    ->modalHeading(fn (ListingReport $record): string => 'Block '.$record->client?->name.'?')
                    ->modalDescription('Suspends their account (all their houses leave Kupanga, sign-in stops) and blocks their phone number from signing up again.')
                    ->schema([
                        Textarea::make('reason')
                            ->label('Reason (staff only)')
                            ->required()
                            ->maxLength(300),
                    ])
                    ->action(function (ListingReport $record, array $data): void {
                        /** @var Client $client */
                        $client = $record->client;
                        app(BlockOwner::class)->block($client, (string) $data['reason']);
                        Notification::make()->success()->title('Owner blocked')->send();
                    }),
                Action::make('dismiss')
                    ->label('Dismiss')
                    ->icon(Heroicon::OutlinedCheck)
                    ->color('gray')
                    ->visible(fn (ListingReport $record): bool => $record->status === ListingReport::STATUS_NEW)
                    ->action(fn (ListingReport $record) => $this->handled($record)),
            ])
            ->emptyStateHeading('No reports')
            ->emptyStateDescription('Reports renters send from a house page on Kupanga appear here.');
    }

    private function handled(ListingReport $record): void
    {
        $record->update(['status' => ListingReport::STATUS_HANDLED, 'handled_at' => now()]);
    }
}
