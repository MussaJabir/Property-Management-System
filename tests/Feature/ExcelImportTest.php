<?php

declare(strict_types=1);

use App\Exports\ImportTemplateExport;
use App\Filament\Operator\Pages\ImportData;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Lease;
use App\Models\Property;
use App\Models\Renter;
use App\Models\Unit;
use App\Models\User;
use App\Services\Import\DataImport;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\PermissionRegistrar;
use Stancl\Tenancy\Facades\Tenancy;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-11 09:00'));
    $this->client = Client::create(['slug' => 'importco', 'name' => 'Import Co', 'status' => 'active']);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->client->id);
    $this->owner = User::create([
        'tenant_id' => $this->client->id, 'type' => User::TYPE_OPERATOR, 'name' => 'Asha',
        'email' => 'asha@import.test', 'password' => 'secret-password', 'status' => User::STATUS_ACTIVE,
    ]);
    $this->owner->assignRole('owner');
    $this->owner->forceFill(['onboarding_completed_at' => now()])->save();
    tenancy()->initialize($this->client);
    $this->importer = app(DataImport::class);
});

afterEach(function () {
    Tenancy::end();
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
});

/** A real .xlsx with a heading row, read back the way the page reads it. @return list<array<string, mixed>> */
function xlsxRows(array $headings, array $rows): array
{
    $sheet = new Spreadsheet;
    $sheet->getActiveSheet()->fromArray([$headings, ...$rows]);
    $path = tempnam(sys_get_temp_dir(), 'imp').'.xlsx';
    (new Xlsx($sheet))->save($path);
    $read = ImportData::readRows($path);
    @unlink($path);

    return $read;
}

function importAll(): void
{
    $i = test()->importer;
    $i->import(DataImport::PROPERTIES, xlsxRows(['name', 'region', 'district', 'area', 'type'], [
        ['Kariakoo Heights', 'Dar es Salaam', 'Ilala', 'Kariakoo', 'mixed'],
    ]));
    $i->import(DataImport::UNITS, xlsxRows(['property_name', 'unit_code', 'type', 'monthly_rent', 'billing_cycle'], [
        ['Kariakoo Heights', 'A1', 'apartment', '300,000', 'quarterly'],
        ['kariakoo heights', 'Shop 2', 'shop', 150000, ''],
    ]));
    $i->import(DataImport::RENTERS, xlsxRows(['full_name', 'phone', 'email'], [
        ['Neema Juma', '0712 345 678', 'neema@example.test'],
        ['Juma Ali', '+255754000111', ''],
    ]));
    $i->import(DataImport::LEASES, xlsxRows(['property_name', 'unit_code', 'tenant_phone', 'start_date', 'monthly_rent', 'billing_cycle', 'deposit_held'], [
        ['Kariakoo Heights', 'A1', '0712345678', '01/03/2026', 300000, 'quarterly', 600000],
    ]));
    $i->import(DataImport::BALANCES, xlsxRows(['tenant_phone', 'amount_owed', 'due_date', 'note'], [
        ['0712345678', 600000, '05/11/2026', 'Rent Sep–Nov'],
    ]));
}

it('imports properties, units, tenants, leases and balances in order', function () {
    importAll();

    $property = Property::query()->sole();
    $a1 = Unit::query()->where('code', 'A1')->sole();
    $lease = Lease::query()->sole();
    $invoice = Invoice::query()->sole();

    expect($property->type)->toBe('mixed')
        ->and($property->location?->name)->toBe('Kariakoo')
        ->and(Unit::query()->count())->toBe(2)
        ->and($a1->rent_amount)->toBe(900_000_00) // 300,000 a month × 3 months
        ->and($a1->fresh()?->status)->toBe(Unit::STATUS_OCCUPIED)
        ->and(Renter::query()->where('full_name', 'Neema Juma')->sole()->getRawOriginal('phone'))->toBe('+255712345678')
        ->and($lease->status)->toBe(Lease::STATUS_ACTIVE)
        ->and($lease->start_date?->toDateString())->toBe('2026-03-01')
        ->and($lease->deposit_amount)->toBe(600_000_00)
        ->and($invoice->status)->toBe(Invoice::STATUS_UNPAID)
        ->and($invoice->total_amount)->toBe(600_000_00)
        ->and($invoice->items()->sole()->description)->toBe('Rent Sep–Nov');
});

it('lists every problem by row and saves nothing when any row is wrong', function () {
    $this->importer->import(DataImport::PROPERTIES, xlsxRows(['name', 'region', 'district'], [['Kariakoo Heights', 'Dar es Salaam', 'Ilala']]));

    $rows = xlsxRows(['property_name', 'unit_code', 'monthly_rent', 'currency'], [
        ['Kariakoo Heights', 'A1', 300000, 'TZS'],
        ['Unknown Place', 'B1', 100000, 'TZS'],
        ['Kariakoo Heights', 'A1', 'lots', 'EUR'],
        ['Kariakoo Heights', '', 100000, ''],
    ]);
    $result = $this->importer->check(DataImport::UNITS, $rows);

    expect($result['errors'])->toHaveKeys([3, 4, 5])
        ->and(implode(' ', $result['errors'][3]))->toContain('no property called "Unknown Place"')
        ->and(implode(' ', $result['errors'][4]))->toContain('monthly_rent must be an amount')->toContain('currency must be TZS or USD')->toContain('already has a unit "A1"')
        ->and(implode(' ', $result['errors'][5]))->toContain('unit_code is empty');

    expect(fn () => $this->importer->import(DataImport::UNITS, $rows))->toThrow(RuntimeException::class);
    expect(Unit::query()->count())->toBe(0);
});

it('refuses a second active lease on a unit and duplicate tenant phones', function () {
    importAll();

    $lease = $this->importer->check(DataImport::LEASES, xlsxRows(['property_name', 'unit_code', 'tenant_phone', 'start_date', 'monthly_rent'], [
        ['Kariakoo Heights', 'A1', '0754000111', '01/12/2026', 300000],
    ]));
    $renter = $this->importer->check(DataImport::RENTERS, xlsxRows(['full_name', 'phone'], [['Someone', '0712345678']]));
    $date = $this->importer->check(DataImport::LEASES, xlsxRows(['property_name', 'unit_code', 'tenant_phone', 'start_date', 'monthly_rent'], [
        ['Kariakoo Heights', 'Shop 2', '0754000111', '2026-12-01', 150000],
    ]));

    expect(implode(' ', $lease['errors'][2]))->toContain('already has an active lease')
        ->and(implode(' ', $renter['errors'][2]))->toContain('already exists')
        ->and(implode(' ', $date['errors'][2]))->toContain('start_date must be a date like 01/12/2026');
});

it('gives each kind a template with its columns', function () {
    expect((new ImportTemplateExport(DataImport::LEASES))->headings())
        ->toBe(['property_name', 'unit_code', 'tenant_phone', 'start_date', 'end_date', 'monthly_rent', 'currency', 'billing_cycle', 'payment_due_day', 'deposit_held']);
});

it('checks and imports an uploaded file from the page', function () {
    $sheet = new Spreadsheet;
    $sheet->getActiveSheet()->fromArray([['name', 'region', 'district'], ['Mwenge Plaza', 'Dar es Salaam', 'Kinondoni']]);
    $path = tempnam(sys_get_temp_dir(), 'up').'.xlsx';
    (new Xlsx($sheet))->save($path);
    $upload = UploadedFile::fake()->createWithContent('properties.xlsx', (string) file_get_contents($path));
    @unlink($path);

    $this->actingAs($this->owner, 'web');
    Filament::setCurrentPanel(Filament::getPanel('operator'));

    Livewire::test(ImportData::class)
        ->set('data.kind', DataImport::PROPERTIES)
        ->set('data.file', $upload)
        ->call('checkFile')
        ->assertSet('readyCount', 1)
        ->assertSet('problems', [])
        ->assertSee('Import 1 rows')
        ->call('importFile');

    expect(Property::query()->where('name', 'Mwenge Plaza')->exists())->toBeTrue();
});
