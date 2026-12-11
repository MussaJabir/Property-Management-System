<?php

namespace App\Filament\Operator\Resources\Expenses\Pages;

use App\Filament\Operator\Resources\Expenses\ExpenseResource;
use App\Models\Client;
use App\Models\Expense;
use App\Support\ApprovalLimits;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Resources\Pages\EditRecord;

class EditExpense extends EditRecord
{
    protected static string $resource = ExpenseResource::class;

    /** Raising an amount above the limit sends it back for approval. */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (ApprovalLimits::exceeds(Client::find(auth()->user()?->tenant_id), ApprovalLimits::EXPENSE, (int) ($data['amount'] ?? 0))
            && ! ApprovalLimits::canApproveAboveLimit(auth()->user())) {
            $data['approval_status'] = Expense::APPROVAL_PENDING;
        }

        return $data;
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
            ForceDeleteAction::make(),
            RestoreAction::make(),
        ];
    }
}
