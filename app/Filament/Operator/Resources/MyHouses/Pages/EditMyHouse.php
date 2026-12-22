<?php

declare(strict_types=1);

namespace App\Filament\Operator\Resources\MyHouses\Pages;

use App\Filament\Operator\Resources\MyHouses\HousePlace;
use App\Filament\Operator\Resources\MyHouses\MyHouseResource;
use App\Models\Unit;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class EditMyHouse extends EditRecord
{
    protected static string $resource = MyHouseResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()->label(__('kupanga.remove_house')),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Unit $unit */
        $unit = $this->getRecord();

        return [...$data, ...HousePlace::formValues($unit->loadMissing('property.location'))];
    }

    /** @param  array<string, mixed>  $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Unit $record */
        return DB::transaction(function () use ($record, $data): Unit {
            $property = HousePlace::propertyFor($data);
            $changes = Arr::except($data, HousePlace::FIELDS);

            if ($record->property_id !== $property->id) {
                $changes['property_id'] = $property->id;
                $changes['code'] = HousePlace::nextCode($property, (string) $data['type']);
            }

            $record->fill($changes);
            // Any change is looked at again before the public sees it.
            $record->forceFill(['review_status' => Unit::REVIEW_PENDING, 'review_note' => null, 'reviewed_at' => null]);
            $record->save();

            return $record;
        });
    }

    protected function getRedirectUrl(): string
    {
        return MyHouseResource::getUrl('index');
    }
}
