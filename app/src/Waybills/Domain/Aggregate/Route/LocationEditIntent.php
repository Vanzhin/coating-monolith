<?php

declare(strict_types=1);

namespace App\Waybills\Domain\Aggregate\Route;

/** Применяет только отличия от увиденного снимка к актуальной версии точки. */
final readonly class LocationEditIntent
{
    private Location $edited;

    public function __construct(private Location $original, Location $input)
    {
        $this->edited = $input->withOmittedFieldsFrom($original);
    }

    public function applyTo(Location $current): Location
    {
        $cityName = $this->edited->city?->name !== $this->original->city?->name ? $this->edited->city?->name : $current->city?->name;
        $cityType = $this->edited->city?->type !== $this->original->city?->type ? $this->edited->city?->type : $current->city?->type;
        $coordinatesChanged = !$this->edited->hasSameCoordinates($this->original);

        return Location::fromArray([
            'id' => null === $current->id ? null : (string) $current->id,
            'country' => $this->edited->country !== $this->original->country ? $this->edited->country : $current->country,
            'city' => null === $cityName ? null : ['name' => $cityName, 'type' => $cityType?->value],
            'streetType' => ($this->edited->streetType !== $this->original->streetType ? $this->edited->streetType : $current->streetType)?->value,
            'street' => $this->edited->street !== $this->original->street ? $this->edited->street : $current->street,
            'house' => $this->edited->house !== $this->original->house ? $this->edited->house : $current->house,
            'enterprise' => $this->edited->enterprise !== $this->original->enterprise ? $this->edited->enterprise : $current->enterprise,
            'latitude' => $coordinatesChanged ? $this->edited->latitude : $current->latitude,
            'longitude' => $coordinatesChanged ? $this->edited->longitude : $current->longitude,
        ]);
    }
}
