<?php

declare(strict_types=1);

namespace App\Filament\Operator\Resources\MyHouses;

use App\Filament\Operator\Resources\MyHouses\Pages\CreateMyHouse;
use App\Filament\Operator\Resources\MyHouses\Pages\EditMyHouse;
use App\Filament\Operator\Resources\MyHouses\Pages\ListMyHouses;
use App\Models\Unit;
use App\Services\Plans\PlanUsage;
use App\Support\ListingOnly;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\SpatieMediaLibraryImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * "My houses": the whole dashboard for an owner on the free Listing plan.
 * One form per house (where it is, what it is, the rent, photos); the
 * location, property and unit behind it are made by the create page.
 */
class MyHouseResource extends Resource
{
    protected static ?string $model = Unit::class;

    protected static ?string $slug = 'my-houses';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHome;

    protected static ?int $navigationSort = -10;

    /** Most photos one house may have. */
    public const MAX_PHOTOS = 8;

    /** Kinds of place an owner can list, by Unit type. */
    public const TYPES = [Unit::TYPE_APARTMENT, Unit::TYPE_ROOM, Unit::TYPE_SHOP, Unit::TYPE_BUSINESS_FRAME, Unit::TYPE_OFFICE];

    public static function getNavigationLabel(): string
    {
        return __('kupanga.my_houses');
    }

    public static function getModelLabel(): string
    {
        return __('kupanga.house');
    }

    public static function getPluralModelLabel(): string
    {
        return __('kupanga.my_houses');
    }

    /** Only Listing-plan owners use this page; everyone else has Units. */
    public static function canAccess(): bool
    {
        return ListingOnly::forCurrentUser();
    }

    public static function canCreate(): bool
    {
        return parent::canCreate()
            && (PlanUsage::forCurrentUser()?->canAdd(PlanUsage::UNITS) ?? true);
    }

    /** @return array<string, string> */
    public static function typeOptions(): array
    {
        return collect(self::TYPES)
            ->mapWithKeys(fn (string $type): array => [$type => __('kupanga.type_'.$type)])
            ->all();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('kupanga.section_where'))
                ->columns(2)
                ->schema([
                    Select::make('region')
                        ->label(__('kupanga.region'))
                        ->options(array_combine(self::REGIONS, self::REGIONS))
                        ->searchable()
                        ->required(),
                    TextInput::make('district')
                        ->label(__('kupanga.district'))
                        ->placeholder('Kinondoni')
                        ->maxLength(80)
                        ->required(),
                    TextInput::make('area')
                        ->label(__('kupanga.area'))
                        ->helperText(__('kupanga.area_help'))
                        ->placeholder('Sinza Mori')
                        ->maxLength(80)
                        ->required(),
                    TextInput::make('street')
                        ->label(__('kupanga.street'))
                        ->maxLength(120),
                ]),
            Section::make(__('kupanga.section_house'))
                ->columns(2)
                ->schema([
                    Select::make('type')
                        ->label(__('kupanga.type'))
                        ->options(self::typeOptions())
                        ->default(Unit::TYPE_APARTMENT)
                        ->required(),
                    TextInput::make('rent_amount')
                        ->label(__('kupanga.rent'))
                        ->prefix('TZS')
                        ->numeric()
                        ->minValue(1000)
                        ->step(1000)
                        ->required()
                        ->formatStateUsing(fn ($state) => $state === null ? null : (int) round(((int) $state) / 100))
                        ->dehydrateStateUsing(fn ($state) => $state === null || $state === '' ? null : (int) round(((float) $state) * 100)),
                    TextInput::make('bedrooms')
                        ->label(__('kupanga.bedrooms'))
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(20),
                    TextInput::make('bathrooms')
                        ->label(__('kupanga.bathrooms'))
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(20),
                    Textarea::make('description')
                        ->label(__('kupanga.description'))
                        ->helperText(__('kupanga.description_help'))
                        ->rows(4)
                        ->maxLength(2000)
                        ->columnSpanFull(),
                    CheckboxList::make('amenities')
                        ->label(__('kupanga.amenities'))
                        ->options(Unit::amenityOptions())
                        ->columns(2)
                        ->columnSpanFull(),
                ]),
            Section::make(__('kupanga.section_photos'))
                ->description(__('kupanga.photos_help'))
                ->schema([
                    SpatieMediaLibraryFileUpload::make('photos')
                        ->hiddenLabel()
                        ->collection('photos')
                        ->multiple()
                        ->reorderable()
                        ->image()
                        ->maxFiles(self::MAX_PHOTOS)
                        ->maxSize(8 * 1024)
                        ->required(),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('property.location'))
            ->columns([
                SpatieMediaLibraryImageColumn::make('photos')
                    ->label('')
                    ->collection('photos')
                    ->conversion('thumb')
                    ->limit(1)
                    ->square(),
                TextColumn::make('type')
                    ->label(__('kupanga.house'))
                    ->formatStateUsing(fn (string $state, Unit $record): string => __('kupanga.type_'.$state).' · '.$record->property?->name)
                    ->description(fn (Unit $record): string => (string) $record->property?->location?->region),
                TextColumn::make('rent_amount')
                    ->label(__('kupanga.rent'))
                    ->formatStateUsing(fn (?int $state): string => 'TZS '.number_format(((int) $state) / 100))
                    ->description(fn (Unit $record): string => __('kupanga.taps', ['calls' => $record->call_taps, 'whatsapp' => $record->whatsapp_taps])),
                TextColumn::make('status')
                    ->label(__('kupanga.status'))
                    ->badge()
                    ->formatStateUsing(fn (Unit $record): string => __('kupanga.status_'.self::publicState($record)))
                    ->color(fn (Unit $record): string => match (self::publicState($record)) {
                        'live' => 'success',
                        'pending', 'expired' => 'warning',
                        'rejected' => 'danger',
                        default => 'gray',
                    })
                    ->description(fn (Unit $record): ?string => match (self::publicState($record)) {
                        'rejected' => $record->review_note,
                        'live' => $record->listed_until ? __('kupanga.live_until', ['date' => $record->listed_until->format('d/m/Y')]) : null,
                        'expired' => __('kupanga.expired_help'),
                        default => null,
                    }),
            ])
            ->recordActions([
                Action::make('renew')
                    ->label(__('kupanga.renew'))
                    ->icon(Heroicon::OutlinedArrowPathRoundedSquare)
                    ->color('success')
                    ->visible(fn (Unit $record): bool => self::canRenew($record))
                    ->action(function (Unit $record): void {
                        $record->renewKupangaListing();
                        Notification::make()->success()
                            ->title(__('kupanga.renewed', ['date' => $record->listed_until?->format('d/m/Y')]))
                            ->send();
                    }),
                EditAction::make(),
                Action::make('markRented')
                    ->label(__('kupanga.mark_rented'))
                    ->icon(Heroicon::OutlinedKey)
                    ->visible(fn (Unit $record): bool => $record->status === Unit::STATUS_VACANT)
                    ->action(fn (Unit $record) => $record->update(['status' => Unit::STATUS_OCCUPIED])),
                Action::make('markAvailable')
                    ->label(__('kupanga.mark_available'))
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->visible(fn (Unit $record): bool => $record->status !== Unit::STATUS_VACANT)
                    ->action(fn (Unit $record) => $record->update(['status' => Unit::STATUS_VACANT])),
            ])
            ->emptyStateHeading(__('kupanga.empty_heading'))
            ->emptyStateDescription(__('kupanga.empty_body'));
    }

    /** Approved, vacant, and ending within a week (or already ended). */
    public static function canRenew(Unit $unit): bool
    {
        return $unit->review_status === Unit::REVIEW_APPROVED
            && $unit->status === Unit::STATUS_VACANT
            && $unit->listed_until !== null
            && $unit->listed_until->lte(now()->addDays(7));
    }

    /** What the owner should know about a house: pending, rejected, rented or live. */
    public static function publicState(Unit $unit): string
    {
        return match (true) {
            $unit->review_status === Unit::REVIEW_PENDING => 'pending',
            $unit->review_status === Unit::REVIEW_REJECTED => 'rejected',
            $unit->status !== Unit::STATUS_VACANT => 'rented',
            $unit->kupangaListingExpired() => 'expired',
            default => 'live',
        };
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMyHouses::route('/'),
            'create' => CreateMyHouse::route('/create'),
            'edit' => EditMyHouse::route('/{record}/edit'),
        ];
    }

    /** Tanzania's regions, for the region picker (house search matches this text). */
    public const REGIONS = [
        'Arusha', 'Dar es Salaam', 'Dodoma', 'Geita', 'Iringa', 'Kagera', 'Katavi', 'Kigoma',
        'Kilimanjaro', 'Lindi', 'Manyara', 'Mara', 'Mbeya', 'Morogoro', 'Mtwara', 'Mwanza',
        'Njombe', 'Pemba North', 'Pemba South', 'Pwani', 'Rukwa', 'Ruvuma', 'Shinyanga', 'Simiyu',
        'Singida', 'Songwe', 'Tabora', 'Tanga', 'Unguja North', 'Unguja South', 'Mjini Magharibi',
    ];
}
