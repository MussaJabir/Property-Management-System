<?php

declare(strict_types=1);

use App\Filament\Operator\Pages\WorkspaceSettings;
use App\Filament\Operator\Resources\Expenses\Pages\CreateExpense;
use App\Filament\Operator\Resources\Expenses\Pages\ListExpenses;
use App\Filament\Operator\Resources\MaintenanceRequests\Pages\ListMaintenanceRequests;
use App\Models\Client;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Location;
use App\Models\MaintenanceRequest;
use App\Models\Property;
use App\Models\Unit;
use App\Models\User;
use App\Reports\Builders\ExpenseReport;
use App\Support\ApprovalLimits;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Stancl\Tenancy\Facades\Tenancy;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-11 09:00'));
    $this->client = Client::create(['slug' => 'approveco', 'name' => 'Approve Co', 'status' => 'active']);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->client->id);
    $this->owner = approvalUser('owner', 'asha');
    $this->manager = approvalUser('manager', 'baraka');
    $this->director = approvalUser('managing-director', 'mama');
    $this->technician = approvalUser('technician', 'tumaini');

    tenancy()->initialize($this->client);
    $location = Location::create(['name' => 'Kariakoo', 'region' => 'Dar es Salaam', 'district' => 'Ilala']);
    $this->property = Property::create(['location_id' => $location->id, 'name' => 'Kariakoo Heights', 'status' => 'active']);
    $this->unit = Unit::create(['property_id' => $this->property->id, 'code' => 'A1', 'status' => Unit::STATUS_OCCUPIED, 'rent_amount' => 0, 'rent_currency' => 'TZS', 'billing_cycle' => 'monthly']);
    $this->category = ExpenseCategory::create(['name' => 'Repairs']);

    // Limits: expenses above 500,000 and work orders above 1,000,000.
    $this->client->update(['settings' => [...($this->client->settings ?? []), ApprovalLimits::EXPENSE => 500_000_00, ApprovalLimits::WORK_ORDER => 1_000_000_00]]);
});

afterEach(function () {
    Tenancy::end();
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
});

function approvalUser(string $role, string $name): User
{
    $user = User::create([
        'tenant_id' => test()->client->id, 'type' => User::TYPE_OPERATOR, 'name' => ucfirst($name),
        'email' => $name.'@approve.test', 'password' => 'secret-password', 'status' => User::STATUS_ACTIVE,
    ]);
    $user->assignRole($role);
    $user->forceFill(['onboarding_completed_at' => now()])->save();

    return $user;
}

function actAs(User $user): void
{
    test()->actingAs($user, 'web');
    app(PermissionRegistrar::class)->setPermissionsTeamId($user->tenant_id);
    Filament::setCurrentPanel(Filament::getPanel('operator'));
}

it('holds an expense above the limit until the owner or a director approves it', function () {
    actAs($this->manager);
    Livewire::test(CreateExpense::class)
        ->fillForm(['category_id' => $this->category->id, 'property_id' => $this->property->id, 'amount' => 800000, 'expense_date' => '2026-12-10', 'description' => 'New water pump'])
        ->call('create')
        ->assertHasNoFormErrors();

    $expense = Expense::query()->sole();
    expect($expense->approval_status)->toBe(Expense::APPROVAL_PENDING)
        ->and((new ExpenseReport(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31')))->rows())->toHaveCount(0);

    // The manager who recorded it cannot approve it.
    Livewire::test(ListExpenses::class)->assertTableActionHidden('approveExpense', $expense);

    actAs($this->director);
    Livewire::test(ListExpenses::class)->callTableAction('approveExpense', $expense);

    expect($expense->fresh()?->approval_status)->toBe(Expense::APPROVAL_APPROVED)
        ->and($expense->fresh()?->approved_by_user_id)->toBe($this->director->id)
        ->and((new ExpenseReport(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31')))->rows())->toHaveCount(1);
});

it('saves expenses within the limit, or by the owner, as approved', function () {
    actAs($this->manager);
    Livewire::test(CreateExpense::class)
        ->fillForm(['category_id' => $this->category->id, 'amount' => 100000, 'expense_date' => '2026-12-10', 'description' => 'Bulbs'])
        ->call('create');

    actAs($this->owner);
    Livewire::test(CreateExpense::class)
        ->fillForm(['category_id' => $this->category->id, 'amount' => 900000, 'expense_date' => '2026-12-10', 'description' => 'Roof'])
        ->call('create');

    expect(Expense::query()->pluck('approval_status')->unique()->all())->toBe([Expense::APPROVAL_APPROVED]);
});

it('records a rejected expense with its reason', function () {
    $expense = Expense::create(['category_id' => $this->category->id, 'amount' => 900_000_00, 'currency' => 'TZS', 'expense_date' => '2026-12-10', 'recorded_by_user_id' => $this->manager->id, 'approval_status' => Expense::APPROVAL_PENDING]);

    actAs($this->owner);
    Livewire::test(ListExpenses::class)->callTableAction('rejectExpense', $expense, data: ['reason' => 'Get a second quote']);

    expect($expense->fresh()?->approval_status)->toBe(Expense::APPROVAL_REJECTED)
        ->and($expense->fresh()?->rejection_reason)->toBe('Get a second quote');
});

it('lets only the owner or a director approve a work order above the limit, never its reporter', function () {
    $request = MaintenanceRequest::create(['unit_id' => $this->unit->id, 'title' => 'Replace lift motor', 'description' => 'x', 'priority' => 'high', 'category' => 'electrical', 'status' => 'pending', 'reported_at' => now(), 'reported_by_user_id' => $this->owner->id]);

    actAs($this->manager);
    Livewire::test(ListMaintenanceRequests::class)->callTableAction('approve', $request, data: ['estimate' => 2000000]);
    expect($request->fresh()?->status)->toBe('pending');

    // The owner reported it, so the owner cannot approve it either.
    actAs($this->owner);
    Livewire::test(ListMaintenanceRequests::class)->callTableAction('approve', $request, data: ['estimate' => 2000000]);
    expect($request->fresh()?->status)->toBe('pending');

    actAs($this->director);
    Livewire::test(ListMaintenanceRequests::class)->callTableAction('approve', $request, data: ['estimate' => 2000000]);
    expect($request->fresh()?->status)->toBe('approved')
        ->and($request->fresh()?->estimated_cost)->toBe(2_000_000_00);

    // Within the limit a manager approves as before.
    $small = MaintenanceRequest::create(['unit_id' => $this->unit->id, 'title' => 'Tap', 'description' => 'x', 'priority' => 'low', 'category' => 'plumbing', 'status' => 'pending', 'reported_at' => now()]);
    actAs($this->manager);
    Livewire::test(ListMaintenanceRequests::class)->callTableAction('approve', $small, data: ['estimate' => 50000]);
    expect($small->fresh()?->status)->toBe('approved');
});

it('shows technicians only the work orders assigned to them', function () {
    $mine = MaintenanceRequest::create(['unit_id' => $this->unit->id, 'title' => 'Fix socket', 'description' => 'x', 'priority' => 'medium', 'status' => 'pending', 'reported_at' => now()]);
    $mine->approve(assigneeId: $this->technician->id);
    $theirs = MaintenanceRequest::create(['unit_id' => $this->unit->id, 'title' => 'Paint hall', 'description' => 'x', 'priority' => 'low', 'status' => 'pending', 'reported_at' => now()]);

    actAs($this->technician);
    Livewire::test(ListMaintenanceRequests::class)
        ->assertCanSeeTableRecords([$mine])
        ->assertCanNotSeeTableRecords([$theirs])
        ->assertTableActionVisible('start', $mine);
});

it('saves the approval limits from settings', function () {
    Tenancy::end();
    actAs($this->owner);

    Livewire::test(WorkspaceSettings::class)
        ->assertSet('data.'.ApprovalLimits::EXPENSE, 500000)
        ->set('data.'.ApprovalLimits::EXPENSE, 250000)
        ->set('data.'.ApprovalLimits::WORK_ORDER, null)
        ->call('save')
        ->assertHasNoErrors();

    $client = $this->client->fresh();
    expect(ApprovalLimits::limit($client, ApprovalLimits::EXPENSE))->toBe(250_000_00)
        ->and(ApprovalLimits::limit($client, ApprovalLimits::WORK_ORDER))->toBeNull();
});
