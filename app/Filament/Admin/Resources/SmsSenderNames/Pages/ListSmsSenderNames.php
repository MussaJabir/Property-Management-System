<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\SmsSenderNames\Pages;

use App\Filament\Admin\Resources\SmsSenderNames\SmsSenderNameResource;
use Filament\Resources\Pages\ListRecords;

class ListSmsSenderNames extends ListRecords
{
    protected static string $resource = SmsSenderNameResource::class;
}
