<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use App\Models\Unit;
use App\Services\Kupanga\ListingReview;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\SpatieMediaLibraryImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Stancl\Tenancy\Database\TenantScope;

/**
 * Houses that owners listed on Kupanga Tanzania, waiting for BJP staff.
 * Nothing an owner on the free Listing plan adds is public until approved
 * here; the owner gets an SMS with the decision.
 */
class KupangaReview extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static string|\UnitEnum|null $navigationGroup = 'Platform';

    protected static ?int $navigationSort = 11;

    protected static ?string $title = 'Kupanga review';

    protected static ?string $slug = 'kupanga-review';

    protected string $view = 'filament.admin.pages.marketplace';

    public static function getNavigationBadge(): ?string
    {
        $pending = self::reviewed()->where('review_status', Unit::REVIEW_PENDING)->count();

        return $pending > 0 ? (string) $pending : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    /** @return Builder<Unit> */
    private static function reviewed(): Builder
    {
        return Unit::query()
            ->withoutGlobalScope(TenantScope::class)
            ->whereNotNull('review_status');
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => self::reviewed()->with(['tenant', 'property.location']))
            ->defaultSort('updated_at')
            ->columns([
                SpatieMediaLibraryImageColumn::make('photos')
                    ->label('Photos')
                    ->collection('photos')
                    ->conversion('thumb')
                    ->limit(4)
                    ->stacked()
                    ->square(),
                TextColumn::make('code')
                    ->label('House')
                    ->description(fn (Unit $record): string => collect([$record->property?->location?->name, $record->property?->location?->district, $record->property?->location?->region])->filter()->implode(', '))
                    ->weight('semibold')
                    ->searchable(),
                TextColumn::make('tenant.name')
                    ->label('Owner')
                    ->description(fn (Unit $record): ?string => $record->ownerClient()?->contact_phone),
                TextColumn::make('rent_amount')
                    ->label('Rent / month')
                    ->formatStateUsing(fn (?int $state): string => 'TZS '.number_format(((int) $state) / 100)),
                TextColumn::make('description')
                    ->label('Description')
                    ->limit(80)
                    ->tooltip(fn (Unit $record): ?string => $record->description)
                    ->wrap(),
                TextColumn::make('review_status')
                    ->label('Review')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        Unit::REVIEW_APPROVED => 'success',
                        Unit::REVIEW_REJECTED => 'danger',
                        default => 'warning',
                    })
                    ->description(fn (Unit $record): ?string => $record->review_note),
                TextColumn::make('call_taps')
                    ->label('Calls / WhatsApp')
                    ->formatStateUsing(fn (Unit $record): string => $record->call_taps.' / '.$record->whatsapp_taps)
                    ->sortable(),
                TextColumn::make('updated_at')
                    ->label('Sent')
                    ->since()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('review_status')
                    ->label('Review')
                    ->options([
                        Unit::REVIEW_PENDING => 'Waiting',
                        Unit::REVIEW_APPROVED => 'Approved',
                        Unit::REVIEW_REJECTED => 'Not approved',
                    ])
                    ->default(Unit::REVIEW_PENDING),
            ])
            ->recordActions([
                Action::make('approve')
                    ->label('Approve')
                    ->icon(Heroicon::OutlinedCheck)
                    ->color('success')
                    ->visible(fn (Unit $record): bool => $record->review_status !== Unit::REVIEW_APPROVED)
                    ->requiresConfirmation()
                    ->modalHeading(fn (Unit $record): string => 'Approve '.$record->publicTitle().'?')
                    ->modalDescription('It goes live on Kupanga Tanzania and the owner gets an SMS.')
                    ->action(function (Unit $record): void {
                        app(ListingReview::class)->approve($record);
                        Notification::make()->success()->title('Approved, owner told by SMS')->send();
                    }),
                Action::make('reject')
                    ->label('Turn down')
                    ->icon(Heroicon::OutlinedXMark)
                    ->color('danger')
                    ->visible(fn (Unit $record): bool => $record->review_status !== Unit::REVIEW_REJECTED)
                    ->modalHeading(fn (Unit $record): string => 'Turn down '.$record->publicTitle())
                    ->modalDescription('The owner gets this reason by SMS and can fix the house and send it again.')
                    ->schema([
                        Textarea::make('reason')
                            ->label('Reason (the owner reads this)')
                            ->placeholder('e.g. Photos are too dark; add photos of the rooms')
                            ->required()
                            ->maxLength(300),
                    ])
                    ->action(function (Unit $record, array $data): void {
                        app(ListingReview::class)->reject($record, (string) $data['reason']);
                        Notification::make()->success()->title('Turned down, owner told by SMS')->send();
                    }),
            ])
            ->emptyStateHeading('Nothing waiting')
            ->emptyStateDescription('Houses that owners add on Kupanga Tanzania appear here for review.');
    }
}
