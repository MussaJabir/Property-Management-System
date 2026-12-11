<?php

declare(strict_types=1);

namespace App\Filament\Operator\Pages;

use App\Exports\ImportTemplateExport;
use App\Filament\Operator\Navigation\NavGroup;
use App\Models\User;
use App\Services\Import\DataImport;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Bring existing records in from Excel: pick what to import, download its
 * template, fill it in, upload, check, import. All rows or none.
 */
class ImportData extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUpTray;

    protected static string|\UnitEnum|null $navigationGroup = NavGroup::SettingsTeam;

    protected static ?int $navigationSort = 95;

    protected static ?string $slug = 'import';

    protected string $view = 'filament.operator.pages.import-data';

    /** @var array<string, mixed> */
    public array $data = ['kind' => DataImport::PROPERTIES, 'file' => null];

    /** Rows of the checked file, ready to import. @var list<array<string, mixed>> */
    public array $rawRows = [];

    /** @var array<int, list<string>> line => problems */
    public array $problems = [];

    public int $readyCount = 0;

    public bool $checked = false;

    public static function getNavigationLabel(): string
    {
        return __('Import from Excel');
    }

    public function getTitle(): string
    {
        return __('Import from Excel');
    }

    public function getSubheading(): string
    {
        return __('Import in order: properties, units, tenants, leases, then opening balances. Each file is saved in full or not at all.');
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $user->tenant_id) {
            return false;
        }

        app(PermissionRegistrar::class)->setPermissionsTeamId($user->tenant_id);

        return $user->hasRole('owner');
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->columns(2)
            ->components([
                Select::make('kind')
                    ->label(__('What are you importing?'))
                    ->options(DataImport::kinds())
                    ->required()
                    ->native(false)
                    ->live()
                    ->afterStateUpdated(fn (Set $set) => $this->resetCheck($set)),
                FileUpload::make('file')
                    ->label(__('Filled-in template (.xlsx or .csv)'))
                    ->acceptedFileTypes([
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        'text/csv', 'text/plain', 'application/vnd.ms-excel',
                    ])
                    ->maxSize(5120)
                    ->storeFiles(false)
                    ->live()
                    ->afterStateUpdated(fn (Set $set) => $this->resetCheck($set, keepFile: true)),
            ]);
    }

    /** Columns of the chosen kind, for the help table. @return array<string, array{0: string, 1: bool}> */
    public function columnsHelp(): array
    {
        return DataImport::columns((string) ($this->data['kind'] ?? DataImport::PROPERTIES));
    }

    public function downloadTemplate(): BinaryFileResponse
    {
        $kind = (string) ($this->data['kind'] ?? DataImport::PROPERTIES);

        return Excel::download(new ImportTemplateExport($kind), "pms-import-{$kind}.xlsx");
    }

    /** Read the uploaded file and list what is wrong, row by row. */
    public function checkFile(): void
    {
        $file = $this->uploadedFile();
        if ($file === null) {
            Notification::make()->title(__('Choose a file first'))->warning()->send();

            return;
        }

        try {
            $this->rawRows = self::readRows($file);
        } catch (Throwable) {
            Notification::make()->title(__('Could not read that file'))->body(__('Save it as .xlsx or .csv from the template and try again.'))->danger()->send();

            return;
        }

        $result = app(DataImport::class)->check((string) $this->data['kind'], $this->rawRows);
        $this->problems = $result['errors'];
        $this->readyCount = count($result['rows']);
        $this->checked = true;
    }

    public function importFile(): void
    {
        if (! $this->checked || $this->problems !== [] || $this->readyCount === 0) {
            return;
        }

        try {
            $saved = app(DataImport::class)->import((string) $this->data['kind'], $this->rawRows);
        } catch (Throwable $e) {
            Notification::make()->title(__('Nothing was saved'))->body($e->getMessage())->danger()->send();

            return;
        }

        Notification::make()->title(__(':count rows imported', ['count' => $saved]))->success()->send();
        $this->rawRows = [];
        $this->problems = [];
        $this->readyCount = 0;
        $this->checked = false;
        $this->data['file'] = null;
    }

    /** @return array<int, Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('template')
                ->label(__('Download template'))
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->action(fn () => $this->downloadTemplate()),
        ];
    }

    /**
     * Heading-keyed rows from an Excel or CSV file.
     *
     * @return list<array<string, mixed>>
     */
    public static function readRows(TemporaryUploadedFile|string $file): array
    {
        $path = $file instanceof TemporaryUploadedFile ? self::localCopy($file) : $file;

        try {
            $sheets = Excel::toArray(new class implements WithHeadingRow {}, $path);
        } finally {
            if ($file instanceof TemporaryUploadedFile) {
                @unlink($path);
            }
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = array_values($sheets[0] ?? []);

        return $rows;
    }

    /** The upload may sit on cloud storage; read it into a short-lived local file. */
    private static function localCopy(TemporaryUploadedFile $file): string
    {
        $extension = strtolower($file->getClientOriginalExtension()) ?: 'xlsx';
        $path = tempnam(sys_get_temp_dir(), 'pms-import-').'.'.$extension;
        file_put_contents($path, (string) $file->get());

        return $path;
    }

    private function uploadedFile(): ?TemporaryUploadedFile
    {
        $file = $this->data['file'] ?? null;
        if (is_array($file)) {
            $file = reset($file) ?: null;
        }

        return $file instanceof TemporaryUploadedFile ? $file : null;
    }

    private function resetCheck(Set $set, bool $keepFile = false): void
    {
        $this->rawRows = [];
        $this->problems = [];
        $this->readyCount = 0;
        $this->checked = false;
        if (! $keepFile) {
            $set('file', null);
        }
    }
}
