<?php

namespace App\Filament\Operator\Resources\Expenses\Tables;

use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Property;
use App\Support\ApprovalLimits;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;

class ExpensesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('expense_date')
                    ->label('Date')
                    ->date('d/m/Y')
                    ->sortable(),

                TextColumn::make('category.name')
                    ->label('Category')
                    ->badge()
                    ->color(fn ($record): string => 'gray')
                    ->searchable(),

                TextColumn::make('property.name')
                    ->label('Property')
                    ->placeholder('— General —')
                    ->searchable()
                    ->toggleable(),

                TextColumn::make('formatted_amount')
                    ->label('Amount')
                    ->sortable(query: fn ($q, string $d) => $q->orderBy('amount', $d)),

                TextColumn::make('description')
                    ->limit(50)
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('approval_status')
                    ->label(__('Approval'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        Expense::APPROVAL_PENDING => __('Waiting for approval'),
                        Expense::APPROVAL_REJECTED => __('Rejected'),
                        default => __('Approved'),
                    })
                    ->color(fn (string $state): string => match ($state) {
                        Expense::APPROVAL_PENDING => 'warning',
                        Expense::APPROVAL_REJECTED => 'danger',
                        default => 'success',
                    })
                    ->description(fn (Expense $record): ?string => $record->rejection_reason),

                TextColumn::make('recordedBy.name')
                    ->label('Recorded by')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('category_id')
                    ->label('Category')
                    ->options(fn () => ExpenseCategory::query()->orderBy('name')->pluck('name', 'id')),

                SelectFilter::make('property_id')
                    ->label('Property')
                    ->options(fn () => Property::query()->orderBy('name')->pluck('name', 'id')),

                Filter::make('this_month')
                    ->label('This month')
                    ->query(fn ($query) => $query->whereBetween('expense_date', [
                        now()->startOfMonth()->toDateString(),
                        now()->endOfMonth()->toDateString(),
                    ])),

                SelectFilter::make('approval_status')
                    ->label(__('Approval'))
                    ->options([
                        Expense::APPROVAL_PENDING => __('Waiting for approval'),
                        Expense::APPROVAL_APPROVED => __('Approved'),
                        Expense::APPROVAL_REJECTED => __('Rejected'),
                    ]),

                TrashedFilter::make(),
            ])
            ->recordActions([
                Action::make('approveExpense')
                    ->label(__('Approve'))
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->visible(fn (Expense $record): bool => $record->isPendingApproval() && ApprovalLimits::refusal(auth()->user(), $record->recorded_by_user_id) === null)
                    ->requiresConfirmation()
                    ->action(function (Expense $record): void {
                        $record->approve((int) auth()->id());
                        Notification::make()->title(__('Expense approved'))->success()->send();
                    }),
                Action::make('rejectExpense')
                    ->label(__('Reject'))
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->visible(fn (Expense $record): bool => $record->isPendingApproval() && ApprovalLimits::refusal(auth()->user(), $record->recorded_by_user_id) === null)
                    ->schema([Textarea::make('reason')->label(__('Reason'))->required()->rows(2)->maxLength(500)])
                    ->action(function (array $data, Expense $record): void {
                        $record->reject((int) auth()->id(), (string) $data['reason']);
                        Notification::make()->title(__('Expense rejected'))->success()->send();
                    }),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                    ForceDeleteBulkAction::make(),
                    RestoreBulkAction::make(),
                ]),
            ])
            ->defaultSort('expense_date', 'desc');
    }
}
