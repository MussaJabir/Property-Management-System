<?php

declare(strict_types=1);

namespace App\Filament\Operator\Resources\MyHouses\Pages;

use App\Filament\Operator\Resources\MyHouses\MyHouseResource;
use App\Models\FeedbackReport;
use App\Models\SuperAdminUser;
use App\Models\Unit;
use App\Models\User;
use App\Notifications\FeedbackReceivedNotification;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

use function Illuminate\Support\defer;

class ListMyHouses extends ListRecords
{
    protected static string $resource = MyHouseResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('upgrade')
                ->label(__('kupanga.upgrade'))
                ->icon(Heroicon::OutlinedSparkles)
                ->color('gray')
                ->modalHeading(__('kupanga.upgrade_heading'))
                ->modalDescription(__('kupanga.upgrade_body'))
                ->modalSubmitActionLabel(__('kupanga.upgrade_confirm'))
                ->action(fn () => $this->requestUpgrade()),
            CreateAction::make()->label(__('kupanga.add_house')),
        ];
    }

    /** Tell BJP this owner wants the full PMS; staff call them back. */
    public function requestUpgrade(): void
    {
        /** @var User $user */
        $user = auth()->user();
        $key = 'kupanga-upgrade:'.$user->getKey();

        if (RateLimiter::tooManyAttempts($key, 1)) {
            Notification::make()->info()->title(__('kupanga.upgrade_already'))->send();

            return;
        }
        RateLimiter::hit($key, 86400);

        $report = FeedbackReport::create([
            'user_id' => $user->getKey(),
            'type' => FeedbackReport::TYPE_IDEA,
            'message' => 'Kupanga owner wants the full PMS. Houses listed: '.Unit::query()->count().'. Phone: '.$user->phone.'.',
            'page_url' => MyHouseResource::getUrl('index'),
            'status' => FeedbackReport::STATUS_NEW,
        ]);

        defer(function () use ($report): void {
            try {
                NotificationFacade::send(SuperAdminUser::all(), new FeedbackReceivedNotification($report));
            } catch (Throwable $e) {
                Log::warning('Upgrade request email failed', ['report_id' => $report->getKey(), 'error' => $e->getMessage()]);
            }
        });

        Notification::make()->success()->title(__('kupanga.upgrade_sent'))->send();
    }
}
