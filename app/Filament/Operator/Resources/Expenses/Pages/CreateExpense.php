<?php

namespace App\Filament\Operator\Resources\Expenses\Pages;

use App\Filament\Operator\Concerns\RedirectsToIndex;
use App\Filament\Operator\Resources\Expenses\ExpenseResource;
use App\Models\Client;
use App\Models\Expense;
use App\Support\ApprovalLimits;
use Filament\Resources\Pages\CreateRecord;

class CreateExpense extends CreateRecord
{
    use RedirectsToIndex;

    protected static string $resource = ExpenseResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['recorded_by_user_id'] = auth()->id();
        $data['approval_status'] = ApprovalLimits::exceeds(Client::find(auth()->user()?->tenant_id), ApprovalLimits::EXPENSE, (int) ($data['amount'] ?? 0))
            && ! ApprovalLimits::canApproveAboveLimit(auth()->user())
            ? Expense::APPROVAL_PENDING
            : Expense::APPROVAL_APPROVED;

        return $data;
    }
}
