<?php

declare(strict_types=1);

namespace App\Filament\Operator\Resources\MyHouses\Pages;

use App\Filament\Operator\Resources\MyHouses\MyHouseResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListMyHouses extends ListRecords
{
    protected static string $resource = MyHouseResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label(__('kupanga.add_house')),
        ];
    }
}
