<?php

declare(strict_types=1);

namespace App\Filament\Operator\Resources\MyHouses;

use App\Models\Location;
use App\Models\Property;
use App\Models\Unit;

/**
 * Turns the "where" part of the My houses form into the Location and
 * Property PMS keeps behind a house: one property per area, reused when the
 * owner lists a second house in the same place.
 */
final class HousePlace
{
    /** Form fields that describe the place, not the unit. */
    public const FIELDS = ['region', 'district', 'area', 'street'];

    /** @param  array<string, mixed>  $data */
    public static function propertyFor(array $data): Property
    {
        $location = Location::query()->firstOrCreate([
            'name' => trim((string) $data['area']),
            'district' => trim((string) $data['district']),
            'region' => trim((string) $data['region']),
        ], [
            'street' => filled($data['street'] ?? null) ? trim((string) $data['street']) : null,
        ]);

        if (filled($data['street'] ?? null) && $location->street !== trim((string) $data['street'])) {
            $location->update(['street' => trim((string) $data['street'])]);
        }

        return Property::query()->firstOrCreate(
            ['location_id' => $location->id],
            ['name' => $location->name, 'status' => 'active'],
        );
    }

    /** The form's "where" values for an existing house. @return array<string, mixed> */
    public static function formValues(Unit $unit): array
    {
        $location = $unit->property?->location;

        return [
            'region' => $location?->region,
            'district' => $location?->district,
            'area' => $location?->name,
            'street' => $location?->street,
        ];
    }

    /** A free code in the property: "Nyumba 1", "Chumba 2"… */
    public static function nextCode(Property $property, string $type): string
    {
        $label = (string) __('kupanga.type_'.$type, [], 'sw');
        $n = Unit::withTrashed()->where('property_id', $property->id)->count() + 1;

        while (Unit::withTrashed()->where('property_id', $property->id)->where('code', $label.' '.$n)->exists()) {
            $n++;
        }

        return $label.' '.$n;
    }
}
