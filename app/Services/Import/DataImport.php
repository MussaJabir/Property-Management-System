<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Filament\Operator\Support\RentFields;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Lease;
use App\Models\Location;
use App\Models\Property;
use App\Models\Renter;
use App\Models\Unit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Propaganistas\LaravelPhone\PhoneNumber;
use RuntimeException;
use Throwable;

/**
 * Bringing a client's existing records in from Excel, one kind at a time and
 * in this order: properties, units, renters, leases, opening balances.
 *
 * check() reads every row and lists what is wrong, by row number; import()
 * saves all rows or none. Amounts are typed in whole money (e.g. 300000) and
 * saved in cents; dates as DD/MM/YYYY (or real Excel dates).
 */
final class DataImport
{
    public const PROPERTIES = 'properties';

    public const UNITS = 'units';

    public const RENTERS = 'renters';

    public const LEASES = 'leases';

    public const BALANCES = 'balances';

    /** @return array<string, string> kind => label, in import order */
    public static function kinds(): array
    {
        return [
            self::PROPERTIES => __('1. Properties'),
            self::UNITS => __('2. Units'),
            self::RENTERS => __('3. Tenants'),
            self::LEASES => __('4. Leases'),
            self::BALANCES => __('5. Opening balances (what tenants owe today)'),
        ];
    }

    /**
     * Template columns: key => [what to type, required].
     *
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function columns(string $kind): array
    {
        return match ($kind) {
            self::PROPERTIES => [
                'name' => [__('Property name, e.g. Kariakoo Heights'), true],
                'region' => [__('Region, e.g. Dar es Salaam'), true],
                'district' => [__('District, e.g. Ilala'), true],
                'area' => [__('Area or street (optional)'), false],
                'type' => [__('residential, commercial or mixed (default residential)'), false],
                'address' => [__('Address (optional)'), false],
            ],
            self::UNITS => [
                'property_name' => [__('Property name, as in the properties file'), true],
                'unit_code' => [__('Unit code, e.g. A1 or Shop 3'), true],
                'type' => [__('room, apartment, business_frame, office, shop or warehouse (default room)'), false],
                'monthly_rent' => [__('Monthly rent, e.g. 300000'), true],
                'currency' => [__('TZS or USD (default TZS)'), false],
                'billing_cycle' => [__('monthly, quarterly, semi_annual or annual (default monthly)'), false],
                'bedrooms' => [__('Number (optional)'), false],
                'bathrooms' => [__('Number (optional)'), false],
            ],
            self::RENTERS => [
                'full_name' => [__('Full name'), true],
                'phone' => [__('Phone, e.g. 0712345678'), true],
                'email' => [__('Email (optional)'), false],
                'type' => [__('individual or business (default individual)'), false],
                'business_name' => [__('Business name (for a business)'), false],
                'id_number' => [__('NIDA or ID number (optional)'), false],
                'tin' => [__('TIN (optional)'), false],
            ],
            self::LEASES => [
                'property_name' => [__('Property name'), true],
                'unit_code' => [__('Unit code'), true],
                'tenant_phone' => [__('Tenant phone, as in the tenants file'), true],
                'start_date' => [__('Start date, DD/MM/YYYY'), true],
                'end_date' => [__('End date, DD/MM/YYYY (optional)'), false],
                'monthly_rent' => [__('Monthly rent, e.g. 300000'), true],
                'currency' => [__('TZS or USD (default TZS)'), false],
                'billing_cycle' => [__('monthly, quarterly, semi_annual or annual (default monthly)'), false],
                'payment_due_day' => [__('Day of the month rent is due, 1–28 (default 5)'), false],
                'deposit_held' => [__('Deposit you hold (optional)'), false],
            ],
            self::BALANCES => [
                'tenant_phone' => [__('Tenant phone'), true],
                'amount_owed' => [__('Amount owed today, e.g. 600000'), true],
                'due_date' => [__('When it was due, DD/MM/YYYY'), true],
                'note' => [__('What it is for (optional), e.g. Rent Oct–Nov'), false],
            ],
            default => throw new RuntimeException("Unknown import kind {$kind}"),
        };
    }

    /**
     * @param  list<array<string, mixed>>  $rows  heading-keyed rows from the file
     * @return array{rows: list<array<string, mixed>>, errors: array<int, list<string>>}
     */
    public function check(string $kind, array $rows): array
    {
        $clean = [];
        $errors = [];
        $seen = [];

        foreach ($rows as $i => $raw) {
            $line = $i + 2; // row 1 is the heading row
            $row = array_map(fn ($v) => is_string($v) ? trim($v) : $v, $raw);
            if (array_filter($row, fn ($v) => $v !== null && $v !== '') === []) {
                continue; // blank line
            }

            $problems = [];
            foreach (self::columns($kind) as $key => [, $required]) {
                if ($required && ($row[$key] ?? '') === '') {
                    $problems[] = __(':column is empty', ['column' => $key]);
                }
            }

            if ($problems === []) {
                [$value, $problems] = match ($kind) {
                    self::PROPERTIES => $this->checkProperty($row, $seen),
                    self::UNITS => $this->checkUnit($row, $seen),
                    self::RENTERS => $this->checkRenter($row, $seen),
                    self::LEASES => $this->checkLease($row, $seen),
                    self::BALANCES => $this->checkBalance($row),
                    default => throw new RuntimeException("Unknown import kind {$kind}"),
                };
                if ($problems === []) {
                    $clean[] = $value;
                }
            }

            if ($problems !== []) {
                $errors[$line] = $problems;
            }
        }

        return ['rows' => $clean, 'errors' => $errors];
    }

    /**
     * Save every row, or nothing if any row is wrong.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public function import(string $kind, array $rows): int
    {
        $checked = $this->check($kind, $rows);
        if ($checked['errors'] !== []) {
            throw new RuntimeException(__('The file has rows to fix; nothing was saved.'));
        }

        return DB::transaction(function () use ($kind, $checked): int {
            foreach ($checked['rows'] as $row) {
                match ($kind) {
                    self::PROPERTIES => $this->saveProperty($row),
                    self::UNITS => Unit::create($row),
                    self::RENTERS => Renter::create($row),
                    self::LEASES => $this->saveLease($row),
                    self::BALANCES => $this->saveBalance($row),
                    default => throw new RuntimeException("Unknown import kind {$kind}"),
                };
            }

            return count($checked['rows']);
        });
    }

    /* ----- Checks: each returns [values to save, problems] ----- */

    /** @param array<string, mixed> $row @param array<string, true> $seen @return array{0: array<string, mixed>, 1: list<string>} */
    private function checkProperty(array $row, array &$seen): array
    {
        $problems = [];
        $name = (string) $row['name'];
        $type = strtolower((string) ($row['type'] ?? '')) ?: 'residential';
        if (! in_array($type, ['residential', 'commercial', 'mixed'], true)) {
            $problems[] = __('type must be residential, commercial or mixed');
        }
        $key = 'p:'.mb_strtolower($name);
        if (isset($seen[$key]) || Property::query()->whereRaw('lower(name) = ?', [mb_strtolower($name)])->exists()) {
            $problems[] = __('a property called ":name" already exists', ['name' => $name]);
        }
        $seen[$key] = true;

        return [[
            'name' => $name, 'type' => $type, 'address' => $row['address'] ?? null,
            'region' => (string) $row['region'], 'district' => (string) $row['district'], 'area' => $row['area'] ?? null,
        ], $problems];
    }

    /** @param array<string, mixed> $row @param array<string, true> $seen @return array{0: array<string, mixed>, 1: list<string>} */
    private function checkUnit(array $row, array &$seen): array
    {
        $problems = [];
        $property = $this->property((string) $row['property_name']);
        if ($property === null) {
            $problems[] = __('no property called ":name" (import properties first)', ['name' => $row['property_name']]);
        }
        $code = (string) $row['unit_code'];
        $type = strtolower((string) ($row['type'] ?? '')) ?: 'room';
        if (! in_array($type, ['room', 'apartment', 'business_frame', 'office', 'shop', 'warehouse'], true)) {
            $problems[] = __('type must be room, apartment, business_frame, office, shop or warehouse');
        }
        [$cycle, $cycleProblem] = $this->cycle($row['billing_cycle'] ?? null);
        [$rent, $rentProblem] = $this->money($row['monthly_rent'], 'monthly_rent');
        [$currency, $currencyProblem] = $this->currency($row['currency'] ?? null);
        $problems = [...$problems, ...array_filter([$cycleProblem, $rentProblem, $currencyProblem])];

        if ($property !== null) {
            $key = 'u:'.$property->id.':'.mb_strtolower($code);
            if (isset($seen[$key]) || Unit::query()->where('property_id', $property->id)->whereRaw('lower(code) = ?', [mb_strtolower($code)])->exists()) {
                $problems[] = __(':property already has a unit ":code"', ['property' => $property->name, 'code' => $code]);
            }
            $seen[$key] = true;
        }

        return [[
            'property_id' => $property?->id, 'code' => $code, 'type' => $type,
            'rent_amount' => $rent * RentFields::monthsFor($cycle), 'rent_currency' => $currency, 'billing_cycle' => $cycle,
            'status' => Unit::STATUS_VACANT,
            'bedrooms' => is_numeric($row['bedrooms'] ?? null) ? (int) $row['bedrooms'] : null,
            'bathrooms' => is_numeric($row['bathrooms'] ?? null) ? (int) $row['bathrooms'] : null,
        ], $problems];
    }

    /** @param array<string, mixed> $row @param array<string, true> $seen @return array{0: array<string, mixed>, 1: list<string>} */
    private function checkRenter(array $row, array &$seen): array
    {
        $problems = [];
        $phone = $this->phone((string) $row['phone']);
        if ($phone === null) {
            $problems[] = __('phone ":phone" is not a valid number', ['phone' => $row['phone']]);
        } elseif (isset($seen['r:'.$phone]) || Renter::query()->where('phone', $phone)->exists()) {
            $problems[] = __('a tenant with phone :phone already exists', ['phone' => $phone]);
        }
        $seen['r:'.$phone] = true;

        $email = (string) ($row['email'] ?? '');
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $problems[] = __('email ":email" is not valid', ['email' => $email]);
        }
        $type = strtolower((string) ($row['type'] ?? '')) ?: Renter::TYPE_INDIVIDUAL;
        if (! in_array($type, [Renter::TYPE_INDIVIDUAL, Renter::TYPE_BUSINESS], true)) {
            $problems[] = __('type must be individual or business');
        }

        return [[
            'type' => $type, 'full_name' => (string) $row['full_name'], 'business_name' => $row['business_name'] ?? null,
            'phone' => $phone, 'email' => $email !== '' ? $email : null,
            'nida_number' => isset($row['id_number']) && $row['id_number'] !== '' ? (string) $row['id_number'] : null,
            'tin_number' => isset($row['tin']) && $row['tin'] !== '' ? (string) $row['tin'] : null,
        ], $problems];
    }

    /** @param array<string, mixed> $row @param array<string, true> $seen @return array{0: array<string, mixed>, 1: list<string>} */
    private function checkLease(array $row, array &$seen): array
    {
        $problems = [];
        $property = $this->property((string) $row['property_name']);
        $unit = $property !== null
            ? Unit::query()->where('property_id', $property->id)->whereRaw('lower(code) = ?', [mb_strtolower((string) $row['unit_code'])])->first()
            : null;
        if ($unit === null) {
            $problems[] = __('no unit ":code" in ":property" (import units first)', ['code' => $row['unit_code'], 'property' => $row['property_name']]);
        }
        $renter = $this->renterByPhone((string) $row['tenant_phone']);
        if ($renter === null) {
            $problems[] = __('no tenant with phone ":phone" (import tenants first)', ['phone' => $row['tenant_phone']]);
        }
        [$start, $startProblem] = $this->date($row['start_date'], 'start_date');
        [$end, $endProblem] = ($row['end_date'] ?? '') === '' ? [null, null] : $this->date($row['end_date'], 'end_date');
        [$cycle, $cycleProblem] = $this->cycle($row['billing_cycle'] ?? null);
        [$rent, $rentProblem] = $this->money($row['monthly_rent'], 'monthly_rent');
        [$deposit, $depositProblem] = ($row['deposit_held'] ?? '') === '' ? [0, null] : $this->money($row['deposit_held'], 'deposit_held');
        [$currency, $currencyProblem] = $this->currency($row['currency'] ?? null);
        $problems = [...$problems, ...array_filter([$startProblem, $endProblem, $cycleProblem, $rentProblem, $depositProblem, $currencyProblem])];

        $dueDay = ($row['payment_due_day'] ?? '') === '' ? 5 : (int) $row['payment_due_day'];
        if ($dueDay < 1 || $dueDay > 28) {
            $problems[] = __('payment_due_day must be between 1 and 28');
        }
        if ($start !== null && $end !== null && $end->lt($start)) {
            $problems[] = __('end_date is before start_date');
        }
        if ($unit !== null) {
            if (isset($seen['l:'.$unit->id]) || Lease::query()->where('unit_id', $unit->id)->where('status', Lease::STATUS_ACTIVE)->exists()) {
                $problems[] = __('unit ":code" already has an active lease', ['code' => $unit->code]);
            }
            $seen['l:'.$unit->id] = true;
        }

        return [[
            'unit_id' => $unit?->id, 'renter_id' => $renter?->id, 'status' => Lease::STATUS_ACTIVE,
            'start_date' => $start?->toDateString(), 'end_date' => $end?->toDateString(),
            'rent_amount' => $rent * RentFields::monthsFor($cycle), 'currency' => $currency, 'billing_cycle' => $cycle,
            'payment_due_day' => $dueDay, 'deposit_amount' => $deposit,
        ], $problems];
    }

    /** @param array<string, mixed> $row @return array{0: array<string, mixed>, 1: list<string>} */
    private function checkBalance(array $row): array
    {
        $problems = [];
        $renter = $this->renterByPhone((string) $row['tenant_phone']);
        $lease = $renter !== null
            ? Lease::query()->where('renter_id', $renter->id)->where('status', Lease::STATUS_ACTIVE)->latest('start_date')->first()
            : null;
        if ($lease === null) {
            $problems[] = __('no active lease for the tenant with phone ":phone" (import leases first)', ['phone' => $row['tenant_phone']]);
        }
        [$amount, $amountProblem] = $this->money($row['amount_owed'], 'amount_owed');
        [$due, $dueProblem] = $this->date($row['due_date'], 'due_date');
        $problems = [...$problems, ...array_filter([$amountProblem, $dueProblem])];
        if ($amountProblem === null && $amount <= 0) {
            $problems[] = __('amount_owed must be more than 0');
        }

        return [[
            'lease_id' => $lease?->id, 'currency' => $lease !== null ? $lease->currency : 'TZS', 'amount' => $amount,
            'due_date' => $due?->toDateString(), 'note' => ($row['note'] ?? '') !== '' ? (string) $row['note'] : __('Opening balance'),
        ], $problems];
    }

    /* ----- Saving ----- */

    /** @param array<string, mixed> $row */
    private function saveProperty(array $row): void
    {
        $location = Location::query()->firstOrCreate(
            ['name' => $row['area'] ?: $row['district'], 'region' => $row['region'], 'district' => $row['district']],
        );
        Property::create([
            'location_id' => $location->id, 'name' => $row['name'], 'type' => $row['type'],
            'address' => $row['address'], 'status' => 'active',
        ]);
    }

    /** Existing tenants: active straight away, no first invoice or portal invite. @param array<string, mixed> $row */
    private function saveLease(array $row): void
    {
        $lease = Lease::create($row);
        $lease->forceFill(['activated_at' => Carbon::parse((string) $row['start_date'])])->saveQuietly();
        Unit::query()->whereKey($row['unit_id'])->update(['status' => Unit::STATUS_OCCUPIED]);
    }

    /** @param array<string, mixed> $row */
    private function saveBalance(array $row): void
    {
        $invoice = Invoice::create([
            'lease_id' => $row['lease_id'], 'status' => Invoice::STATUS_DRAFT, 'currency' => $row['currency'],
            'billing_period_start' => $row['due_date'], 'billing_period_end' => $row['due_date'], 'due_date' => $row['due_date'],
        ]);
        $invoice->items()->create(['description' => $row['note'], 'type' => InvoiceItem::TYPE_OTHER, 'quantity' => 1, 'unit_price' => $row['amount']]);
        $invoice->refresh()->issue();
    }

    /* ----- Helpers ----- */

    private function property(string $name): ?Property
    {
        return Property::query()->whereRaw('lower(name) = ?', [mb_strtolower(trim($name))])->first();
    }

    private function renterByPhone(string $phone): ?Renter
    {
        $e164 = $this->phone($phone);

        return $e164 === null ? null : Renter::query()->where('phone', $e164)->first();
    }

    private function phone(string $value): ?string
    {
        try {
            $number = new PhoneNumber($value, 'TZ');

            return $number->isValid() ? $number->formatE164() : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array{0: int, 1: ?string} cents */
    private function money(mixed $value, string $column): array
    {
        $clean = is_string($value) ? str_replace([',', ' '], '', $value) : $value;
        if (! is_numeric($clean) || (float) $clean < 0) {
            return [0, __(':column must be an amount like 300000', ['column' => $column])];
        }

        return [(int) round(((float) $clean) * 100), null];
    }

    /** @return array{0: ?Carbon, 1: ?string} */
    private function date(mixed $value, string $column): array
    {
        try {
            if (is_numeric($value)) {
                return [Carbon::instance(ExcelDate::excelToDateTimeObject((float) $value))->startOfDay(), null];
            }
            $date = Carbon::createFromFormat('d/m/Y', (string) $value);
            if ($date !== null && $date->format('d/m/Y') === (string) $value) {
                return [$date->startOfDay(), null];
            }
        } catch (Throwable) {
            // fall through
        }

        return [null, __(':column must be a date like 01/12/2026', ['column' => $column])];
    }

    /** @return array{0: string, 1: ?string} */
    private function cycle(mixed $value): array
    {
        $cycle = strtolower(trim((string) $value)) ?: Lease::BILLING_MONTHLY;
        if (! in_array($cycle, [Lease::BILLING_MONTHLY, Lease::BILLING_QUARTERLY, Lease::BILLING_SEMI_ANNUAL, Lease::BILLING_ANNUAL], true)) {
            return [Lease::BILLING_MONTHLY, __('billing_cycle must be monthly, quarterly, semi_annual or annual')];
        }

        return [$cycle, null];
    }

    /** @return array{0: string, 1: ?string} */
    private function currency(mixed $value): array
    {
        $currency = strtoupper(trim((string) $value)) ?: 'TZS';
        if (! in_array($currency, ['TZS', 'USD'], true)) {
            return ['TZS', __('currency must be TZS or USD')];
        }

        return [$currency, null];
    }
}
