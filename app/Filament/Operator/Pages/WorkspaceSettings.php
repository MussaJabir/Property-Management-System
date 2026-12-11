<?php

namespace App\Filament\Operator\Pages;

use App\Exceptions\SelcomUnavailable;
use App\Filament\Operator\Navigation\NavGroup;
use App\Filament\Operator\Support\ShortStays;
use App\Models\Client;
use App\Models\SelcomAccount;
use App\Models\Subscription;
use App\Services\Payments\Selcom\SelcomClient;
use App\Services\Plans\PlanUsage;
use App\Services\RentInvoiceGenerator;
use App\Support\ApprovalLimits;
use App\Support\RentReminders;
use App\Support\RequestAlerts;
use App\Support\TwoStepLogin;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;

/**
 * Workspace Settings — Owner-only Filament page. Consolidates everything a
 * landlord configures into one tabbed screen: business profile, branding,
 * preferences, Selcom payment keys, account security (password), and a
 * read-only view of their PMS subscription.
 */
class WorkspaceSettings extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static ?string $navigationLabel = 'Settings';

    protected static string|\UnitEnum|null $navigationGroup = NavGroup::SettingsTeam;

    protected static ?int $navigationSort = 10;

    protected string $view = 'filament.operator.pages.workspace-settings';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public ?Client $client = null;

    public ?Subscription $subscription = null;

    public ?SelcomAccount $selcom = null;

    public static function canAccess(): bool
    {
        $user = auth()->user();

        if (! $user || ! $user->tenant_id) {
            return false;
        }

        // Defensive: ensure Spatie's team context is set before hasRole().
        app(PermissionRegistrar::class)->setPermissionsTeamId($user->tenant_id);

        return $user->hasRole('owner');
    }

    public function mount(): void
    {
        $tenantId = auth()->user()?->tenant_id;

        if (! $tenantId) {
            abort(404);
        }

        $this->client = Client::find($tenantId);

        if (! $this->client) {
            abort(404);
        }

        $this->subscription = $this->client->subscriptions()
            ->with('plan')
            ->latest('started_at')
            ->first();

        $this->selcom = SelcomAccount::forClient($this->client);

        $this->form->fill([
            'name' => $this->client->name,
            'contact_email' => $this->client->contact_email,
            'contact_phone' => $this->client->contact_phone,
            'logo_path' => $this->client->logo_path,
            'icon_path' => $this->client->icon_path,
            TwoStepLogin::SETTING => TwoStepLogin::requiredByWorkspace($this->client),
            'brand_primary_color' => $this->client->brand_primary_color,
            'default_locale' => $this->client->settings['default_locale'] ?? 'en',
            'auto_invoices' => RentInvoiceGenerator::enabledFor($this->client),
            RentReminders::SETTING => RentReminders::daysFor($this->client),
            ApprovalLimits::EXPENSE => self::wholeMoney(ApprovalLimits::limit($this->client, ApprovalLimits::EXPENSE)),
            ApprovalLimits::WORK_ORDER => self::wholeMoney(ApprovalLimits::limit($this->client, ApprovalLimits::WORK_ORDER)),
            'request_email' => RequestAlerts::emailEnabled($this->client),
            'request_sms' => (bool) ($this->client->settings['request_sms'] ?? false),
            'request_sms_numbers' => array_map(RequestAlerts::display(...), RequestAlerts::smsNumbers($this->client)),
            'check_in_time' => ShortStays::checkInTime($this->client),
            'check_out_time' => ShortStays::checkOutTime($this->client),
            'selcom_enabled' => $this->selcom !== null && $this->selcom->enabled,
            'selcom_mode' => $this->selcom->mode ?? SelcomAccount::MODE_SANDBOX,
            'selcom_vendor' => $this->selcom?->vendor,
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Tabs::make('Settings')
                    ->columnSpanFull()
                    ->tabs([
                        Tab::make('Business')
                            ->icon('heroicon-o-building-office-2')
                            ->schema([
                                TextInput::make('name')
                                    ->label('Business name')
                                    ->required()
                                    ->maxLength(150),

                                TextInput::make('contact_email')
                                    ->label('Email address')
                                    ->email()
                                    ->maxLength(150),

                                TextInput::make('contact_phone')
                                    ->label('Phone number')
                                    ->tel()
                                    ->maxLength(20)
                                    ->helperText(__('Your WhatsApp number. Visitors to your website book and ask questions on it. Local (0712…) or international (+255…).')),
                            ]),

                        Tab::make('Branding')
                            ->icon('heroicon-o-swatch')
                            ->schema([
                                FileUpload::make('logo_path')
                                    ->label('Logo')
                                    ->image()->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                                    // Public storage (B2 in production), never the
                                    // server's own disk: the website shows it.
                                    ->disk(Client::logoDisk())
                                    ->visibility('public')
                                    ->directory('client-logos')
                                    ->helperText(__('Shown on your website and renter portal. A square mark or your full name logo both work.'))
                                    ->imageEditor()
                                    ->maxSize(2048),

                                FileUpload::make('icon_path')
                                    ->label(__('Tab icon'))
                                    ->helperText(__('The small picture in the browser tab and on phone home screens. Use a square version of your logo, e.g. just the symbol.'))
                                    ->image()->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])
                                    ->disk(Client::logoDisk())
                                    ->visibility('public')
                                    ->directory('client-icons')
                                    // Cropped square and kept small: it is shown at 16 to 180 px.
                                    ->imageCropAspectRatio('1:1')
                                    ->imageResizeTargetWidth('512')
                                    ->imageResizeTargetHeight('512')
                                    ->imageEditor()
                                    ->maxSize(2048),

                                ColorPicker::make('brand_primary_color')
                                    ->label('Brand colour')
                                    ->helperText('Used across your public website and renter portal.'),
                            ]),

                        Tab::make('Preferences')
                            ->icon('heroicon-o-language')
                            ->schema([
                                Select::make('default_locale')
                                    ->label('Default language for your workspace')
                                    ->options([
                                        'en' => 'English',
                                        'sw' => 'Kiswahili',
                                    ])
                                    ->default('en')
                                    ->required()
                                    ->native(false),

                                Grid::make(2)
                                    ->visible(fn (): bool => ShortStays::enabled())
                                    ->schema([
                                        // Shown with AM/PM; saved as 24-hour "14:00".
                                        Select::make('check_in_time')
                                            ->label(__('Guests check in from'))
                                            ->options(fn (?string $state): array => ShortStays::timeOptions($state))
                                            ->selectablePlaceholder(false)
                                            ->searchable()
                                            ->native(false),
                                        Select::make('check_out_time')
                                            ->label(__('Guests check out by'))
                                            ->options(fn (?string $state): array => ShortStays::timeOptions($state))
                                            ->selectablePlaceholder(false)
                                            ->searchable()
                                            ->native(false)
                                            ->helperText(__('Guests still in after this on their last day show as late at the front desk.')),
                                    ]),

                                Toggle::make('auto_invoices')
                                    ->label(__('Create rent invoices automatically'))
                                    ->helperText(__('Each active lease gets its rent invoice when a new period starts, and its first invoice (with the deposit) when it is activated.')),

                                Select::make(RentReminders::SETTING)
                                    ->label(__('Remind renters before rent is due'))
                                    ->options(RentReminders::options())
                                    ->selectablePlaceholder(false)
                                    ->native(false)
                                    ->helperText(__('One email per unpaid invoice, to the renter\'s email or portal account.')),

                                TextInput::make(ApprovalLimits::EXPENSE)
                                    ->label(__('Expenses above this need approval'))
                                    ->prefix('TZS')
                                    ->numeric()
                                    ->minValue(0)
                                    ->placeholder(__('No limit'))
                                    ->helperText(__('By the owner or a managing director, never the person who recorded it. Leave empty for no limit.')),

                                TextInput::make(ApprovalLimits::WORK_ORDER)
                                    ->label(__('Work orders estimated above this need approval'))
                                    ->prefix('TZS')
                                    ->numeric()
                                    ->minValue(0)
                                    ->placeholder(__('No limit'))
                                    ->helperText(__('By the owner or a managing director, never the person who reported it. Leave empty for no limit.')),
                            ]),

                        Tab::make(__('Alerts'))
                            ->icon('heroicon-o-bell')
                            ->schema([
                                Placeholder::make('alerts_intro')
                                    ->hiddenLabel()
                                    ->content(__('How your team hears about a new request from your website. Everyone always sees it in the dashboard bell.')),
                                Toggle::make('request_email')
                                    ->label(__('Email every staff member')),
                                Toggle::make('request_sms')
                                    ->label(__('Send an SMS'))
                                    ->helperText(__('One short SMS with the name, phone and a link that opens the request.'))
                                    ->live(),
                                TagsInput::make('request_sms_numbers')
                                    ->label(__('SMS goes to'))
                                    ->placeholder(__('Type a number, e.g. 0754 000 111, then press Enter'))
                                    ->visible(fn (Get $get): bool => (bool) $get('request_sms'))
                                    ->required(fn (Get $get): bool => (bool) $get('request_sms'))
                                    ->nestedRecursiveRules([
                                        fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                                            if (! is_string($value) || RequestAlerts::normalise($value) === null) {
                                                $fail(__(':value is not a valid phone number.', ['value' => is_string($value) ? $value : '']));
                                            }
                                        },
                                    ]),
                            ]),

                        Tab::make(__('Payments'))
                            ->icon('heroicon-o-device-phone-mobile')
                            ->badge(SelcomAccount::platformReady() ? null : __('Coming soon'))
                            ->schema(SelcomAccount::platformReady() ? $this->paymentsTab() : [
                                Placeholder::make('selcom_coming_soon')
                                    ->label(__('Mobile money payments'))
                                    ->content(__('Automatic mobile money payments are coming soon: renters and guests will get a payment prompt on their phone, and payments will be recorded for you. Until then, record payments with "Record payment".')),
                            ]),

                        Tab::make('Security')
                            ->icon('heroicon-o-lock-closed')
                            ->schema([
                                Toggle::make(TwoStepLogin::SETTING)
                                    ->label(__('Require 2-step login for owners and managers'))
                                    ->helperText(__('They sign in with their password and a 6-digit code from an authenticator app (Google Authenticator, Microsoft Authenticator…). Each person sets it up once, on their profile page. Recommended.')),

                                Placeholder::make('security_note')
                                    ->label(__('Your password'))
                                    ->content('Change the password for your own account. Leave blank to keep your current password.'),

                                TextInput::make('new_password')
                                    ->label('New password')
                                    ->password()
                                    ->revealable()
                                    ->minLength(8)
                                    ->confirmed()
                                    ->autocomplete('new-password')
                                    ->dehydrated(false),

                                TextInput::make('new_password_confirmation')
                                    ->label('Confirm new password')
                                    ->password()
                                    ->revealable()
                                    ->autocomplete('new-password')
                                    ->dehydrated(false),
                            ]),

                        Tab::make('Subscription')
                            ->icon('heroicon-o-credit-card')
                            ->schema([
                                Placeholder::make('plan')
                                    ->label(__('Current plan'))
                                    ->content(fn (): string => $this->planName()),

                                Placeholder::make('plan_limits')
                                    ->label(__('What it includes'))
                                    ->content(fn (): string => $this->planLimits()),

                                Placeholder::make('sub_status')
                                    ->label(__('Status'))
                                    ->content(fn (): string => $this->subscriptionStatus()),

                                Placeholder::make('renews')
                                    ->label(__('Paid until'))
                                    ->visible(fn (): bool => $this->subscription?->ends_at !== null)
                                    ->content(fn (): string => $this->subscription?->ends_at?->format('d/m/Y') ?? '—'),

                                Placeholder::make('sub_help')
                                    ->label(__('Need a different plan?'))
                                    ->content('To change your plan or settle your subscription, contact the BJP Technologies team.'),
                            ]),
                    ]),
            ]);
    }

    /**
     * Selcom keys. The key and secret are never shown again once saved;
     * leaving them blank keeps the saved ones. Payments can only be turned
     * on after Test connection has worked with the saved keys.
     *
     * @return array<int, mixed>
     */
    private function paymentsTab(): array
    {
        $savedHint = fn (): ?string => $this->selcom?->hasCredentials() ? __('Saved. Leave blank to keep it.') : null;

        return [
            Placeholder::make('selcom_intro')
                ->label(__('Mobile money payments'))
                ->content(__('Let renters and guests pay invoices by mobile money through your own Selcom merchant account. Money goes straight to your Selcom account; ask Selcom for your vendor ID, API key and API secret.')),

            Placeholder::make('selcom_status')
                ->label(__('Connection'))
                ->content(fn (): string => $this->selcomStatus()),

            Select::make('selcom_mode')
                ->label(__('Account type'))
                ->options([
                    SelcomAccount::MODE_SANDBOX => __('Sandbox (testing, no real money)'),
                    SelcomAccount::MODE_LIVE => __('Live (real payments)'),
                ])
                ->default(SelcomAccount::MODE_SANDBOX)
                ->required()
                ->native(false),

            TextInput::make('selcom_vendor')
                ->label(__('Vendor ID'))
                ->maxLength(50),

            Grid::make(2)->schema([
                TextInput::make('selcom_api_key')
                    ->label(__('API key'))
                    ->password()
                    ->revealable()
                    ->autocomplete('off')
                    ->maxLength(255)
                    ->placeholder($savedHint),
                TextInput::make('selcom_api_secret')
                    ->label(__('API secret'))
                    ->password()
                    ->revealable()
                    ->autocomplete('off')
                    ->maxLength(255)
                    ->placeholder($savedHint),
            ]),

            Actions::make([
                Action::make('testSelcom')
                    ->label(__('Test connection'))
                    ->icon('heroicon-o-signal')
                    ->color('gray')
                    ->disabled(fn (): bool => ! $this->selcom?->hasCredentials())
                    ->tooltip(fn (): ?string => $this->selcom?->hasCredentials() ? null : __('Save your keys first.'))
                    ->action(fn () => $this->testSelcom()),
            ]),

            Toggle::make('selcom_enabled')
                ->label(__('Take payments through Selcom'))
                ->helperText(__('Shows "Request payment" on invoices. Works once Test connection has passed.')),
        ];
    }

    /** The plan from the subscription, else the plan BJP set on the workspace. */
    private function planName(): string
    {
        $plan = $this->subscription->plan ?? $this->client?->plan;

        return $plan !== null ? $plan->name : __('No plan (no limits)');
    }

    private function planLimits(): string
    {
        $usage = $this->client !== null ? PlanUsage::for($this->client) : null;

        if ($usage === null || $usage->plan() === null) {
            return __('Everything, with no limits.');
        }

        $part = fn (string $resource, string $label): string => $usage->limit($resource) !== null
            ? __(':used of :limit :what', ['used' => number_format($usage->used($resource)), 'limit' => number_format((int) $usage->limit($resource)), 'what' => $label])
            : __('Unlimited :what', ['what' => $label]);

        return implode(' · ', [
            $part(PlanUsage::PROPERTIES, __('properties')),
            $part(PlanUsage::UNITS, __('units')),
            $part(PlanUsage::STAFF, __('staff')),
        ]);
    }

    private function subscriptionStatus(): string
    {
        if ($this->subscription !== null) {
            return __(ucfirst((string) $this->subscription->status));
        }

        if ($this->client?->trial_ends_at !== null && $this->client->trial_ends_at->isFuture()) {
            return __('Free trial until :date', ['date' => $this->client->trial_ends_at->format('d/m/Y')]);
        }

        return $this->client?->isActive() ? __('Active') : __(ucfirst((string) $this->client?->status));
    }

    private function selcomStatus(): string
    {
        if (! $this->selcom?->hasCredentials()) {
            return __('Not set up');
        }

        if ($this->selcom->verified_at === null) {
            return __('Keys saved, not tested yet');
        }

        return __('Connected (tested :date)', ['date' => $this->selcom->verified_at->format('d/m/Y H:i')]);
    }

    /**
     * Ask Selcom for today's orders with the saved keys: a read-only call
     * that only works when the vendor, key and secret are right.
     */
    public function testSelcom(): void
    {
        $account = $this->selcom;

        if ($account === null || ! $account->hasCredentials()) {
            Notification::make()->warning()->title(__('Save your Selcom keys first'))->send();

            return;
        }

        try {
            $today = Carbon::today();
            $response = SelcomClient::for($account)->listOrders($today, $today);
        } catch (SelcomUnavailable $e) {
            Notification::make()->danger()->title(__('Connection failed'))->body($e->getMessage())->send();

            return;
        }

        if (! $response->successful()) {
            Notification::make()->danger()->title(__('Selcom refused the keys'))
                ->body(trim($response->resultCode.' '.$response->message))->send();

            return;
        }

        $account->forceFill(['verified_at' => now()])->save();

        Notification::make()->success()->title(__('Connected to Selcom'))
            ->body(__('You can now turn on payments through Selcom.'))->send();
    }

    /**
     * Save the Payments tab. Changing the account type or any key clears
     * the last test, and payments stay off until a test passes.
     *
     * @param  array<string, mixed>  $data
     */
    private function saveSelcom(array $data): void
    {
        // Coming soon: the tab has no fields, so there is nothing to save.
        if (! SelcomAccount::platformReady()) {
            return;
        }

        $vendor = filled($data['selcom_vendor'] ?? null) ? trim((string) $data['selcom_vendor']) : null;
        $key = $this->data['selcom_api_key'] ?? null;
        $secret = $this->data['selcom_api_secret'] ?? null;
        $wantsEnabled = (bool) ($data['selcom_enabled'] ?? false);

        $account = $this->selcom ?? new SelcomAccount;

        if (! $account->exists && $vendor === null && blank($key) && blank($secret) && ! $wantsEnabled) {
            return;
        }

        $account->forceFill(['tenant_id' => $this->client?->getKey()]);
        $account->mode = (string) ($data['selcom_mode'] ?? SelcomAccount::MODE_SANDBOX);
        $account->vendor = $vendor;
        if (filled($key)) {
            $account->api_key = trim((string) $key);
        }
        if (filled($secret)) {
            $account->api_secret = trim((string) $secret);
        }

        // The encrypted casts re-encrypt on every set, so compare the
        // plain values rather than trusting isDirty() for the key/secret.
        $changed = $account->isDirty(['mode', 'vendor'])
            || (filled($key) && $key !== $account->getOriginal('api_key'))
            || (filled($secret) && $secret !== $account->getOriginal('api_secret'));

        if ($changed) {
            $account->verified_at = null;
        }

        $account->enabled = $wantsEnabled && $account->hasCredentials() && $account->verified_at !== null;
        $account->save();

        $this->selcom = $account;
        $this->data['selcom_api_key'] = null;
        $this->data['selcom_api_secret'] = null;
        $this->data['selcom_enabled'] = $account->enabled;

        if ($wantsEnabled && ! $account->enabled) {
            Notification::make()->warning()->title(__('Selcom payments are still off'))
                ->body(__('Press Test connection, then turn payments on and save again.'))->send();
        }
    }

    public function save(): void
    {
        if (! $this->client) {
            return;
        }

        $data = $this->form->getState();

        $settings = $this->client->settings ?? [];
        $settings['default_locale'] = $data['default_locale'] ?? 'en';
        $settings['auto_invoices'] = (bool) ($data['auto_invoices'] ?? true);
        $settings[RentReminders::SETTING] = (int) ($data[RentReminders::SETTING] ?? RentReminders::DEFAULT_DAYS);
        foreach ([ApprovalLimits::EXPENSE, ApprovalLimits::WORK_ORDER] as $limitKey) {
            $value = $data[$limitKey] ?? null;
            $settings[$limitKey] = is_numeric($value) && (float) $value > 0 ? (int) round(((float) $value) * 100) : null;
        }
        $settings['request_email'] = (bool) ($data['request_email'] ?? true);
        $settings['request_sms'] = (bool) ($data['request_sms'] ?? false);
        if (array_key_exists('request_sms_numbers', $data)) {
            $settings['request_sms_numbers'] = array_values(array_unique(array_filter(array_map(
                fn (mixed $number): ?string => is_string($number) ? RequestAlerts::normalise($number) : null,
                (array) $data['request_sms_numbers'],
            ))));
        }
        $settings[TwoStepLogin::SETTING] = (bool) ($data[TwoStepLogin::SETTING] ?? false);

        if (ShortStays::enabled()) {
            $settings['check_in_time'] = $data['check_in_time'] ?? ShortStays::DEFAULT_CHECK_IN;
            $settings['check_out_time'] = $data['check_out_time'] ?? ShortStays::DEFAULT_CHECK_OUT;
        }

        $this->client->update([
            'name' => $data['name'],
            'contact_email' => $data['contact_email'],
            'contact_phone' => $data['contact_phone'],
            'logo_path' => $data['logo_path'],
            'icon_path' => $data['icon_path'] ?? null,
            'brand_primary_color' => $data['brand_primary_color'],
            'settings' => $settings,
        ]);

        $this->saveSelcom($data);

        // Security tab: update the signed-in user's password if a new one was
        // entered. Fields are dehydrated(false), so read raw form state.
        $newPassword = $this->data['new_password'] ?? null;
        if (filled($newPassword)) {
            $user = auth()->user();
            $user->forceFill([
                'password' => Hash::make($newPassword),
                'must_change_password' => false,
            ])->save();

            $this->data['new_password'] = null;
            $this->data['new_password_confirmation'] = null;
        }

        Notification::make()
            ->title('Settings saved')
            ->success()
            ->send();
    }

    /** Cents to whole money for the form; null stays empty. */
    private static function wholeMoney(?int $cents): ?int
    {
        return $cents === null ? null : intdiv($cents, 100);
    }
}
