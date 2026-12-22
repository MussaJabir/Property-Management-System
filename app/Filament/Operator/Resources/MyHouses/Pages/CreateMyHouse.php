<?php

declare(strict_types=1);

namespace App\Filament\Operator\Resources\MyHouses\Pages;

use App\Filament\Operator\Resources\MyHouses\HousePlace;
use App\Filament\Operator\Resources\MyHouses\MyHouseResource;
use App\Models\Unit;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class CreateMyHouse extends CreateRecord
{
    protected static string $resource = MyHouseResource::class;

    /** @param  array<string, mixed>  $data */
    protected function handleRecordCreation(array $data): Model
    {
        return DB::transaction(function () use ($data): Unit {
            $property = HousePlace::propertyFor($data);
            $type = (string) $data['type'];

            $unit = Unit::create([
                ...Arr::except($data, HousePlace::FIELDS),
                'property_id' => $property->id,
                'code' => HousePlace::nextCode($property, $type),
                'status' => Unit::STATUS_VACANT,
                'rental_mode' => Unit::RENTAL_LONG_TERM,
                'rent_currency' => 'TZS',
                'billing_cycle' => Unit::BILLING_MONTHLY,
                'on_marketplace' => true,
            ]);

            // Nothing goes public before BJP staff have looked at it.
            $unit->forceFill(['review_status' => Unit::REVIEW_PENDING])->save();

            return $unit;
        });
    }

    protected function getRedirectUrl(): string
    {
        return MyHouseResource::getUrl('index');
    }
}
