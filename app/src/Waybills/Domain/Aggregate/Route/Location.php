<?php

declare(strict_types=1);

namespace App\Waybills\Domain\Aggregate\Route;

use App\Shared\Infrastructure\Exception\AppException;
use Symfony\Component\Uid\Uuid;

final readonly class Location implements \JsonSerializable
{
    public const string DEFAULT_COUNTRY = 'Россия';

    public string $name;
    public string $country;
    public ?Settlement $city;
    public string $street;
    public string $house;
    public ?string $enterprise;

    public function __construct(
        string $country = self::DEFAULT_COUNTRY,
        Settlement|string|null $city = '',
        string $street = '',
        string $house = '',
        ?string $enterprise = null,
        public ?float $latitude = null,
        public ?float $longitude = null,
        public ?Uuid $id = null,
        private bool $reference = false,
    ) {
        $country = trim($country);
        $city = is_string($city) || null === $city ? Settlement::fromArray($city) : $city;
        $street = trim($street);
        $house = trim($house);
        if (!$reference && 1 === preg_match('/\A[\s\p{Z}]*\z/u', $country.(null === $city ? '' : $city->name).$street.$house)) {
            throw new AppException('Укажите адрес точки маршрута.');
        }
        if ((null === $latitude) !== (null === $longitude)) {
            throw new AppException('Укажите и широту, и долготу.');
        }
        if (null !== $latitude && null !== $longitude && (!is_finite($latitude) || !is_finite($longitude))) {
            throw new AppException('Координаты должны быть конечными числами.');
        }
        if (null !== $latitude && ($latitude < -90 || $latitude > 90)) {
            throw new AppException('Широта должна находиться в диапазоне от -90 до 90 градусов.');
        }
        if (null !== $longitude && ($longitude < -180 || $longitude > 180)) {
            throw new AppException('Долгота должна находиться в диапазоне от -180 до 180 градусов.');
        }

        $enterprise = null === $enterprise ? null : trim($enterprise);
        $this->country = $country;
        $this->city = $city;
        $this->street = $street;
        $this->house = $house;
        $this->enterprise = '' === $enterprise ? null : $enterprise;
        $this->name = implode(', ', array_filter([$country, $city?->toString(), $street, $house], static fn (?string $part): bool => null !== $part && '' !== $part));
    }

    /**
     * Ссылка на точку справочника без адресных данных: значение адреса берётся из
     * актуальной записи Locations при чтении и сохранении. Такой объект нельзя
     * показывать пользователю и нельзя сохранять как снимок.
     */
    public static function reference(Uuid $id): self
    {
        return new self('', '', '', '', null, null, null, $id, true);
    }

    public function isReference(): bool
    {
        return $this->reference;
    }

    public function hasAddress(): bool
    {
        return 1 !== preg_match('/\A[\s\p{Z}]*\z/u', $this->country.(null === $this->city ? '' : $this->city->name).$this->street.$this->house);
    }

    public function equals(self $other): bool
    {
        return $this->country === $other->country
            && (null === $this->city ? null === $other->city : $this->city->equals($other->city))
            && $this->street === $other->street
            && $this->house === $other->house;
    }

    public function samePlace(self $other): bool
    {
        if (null !== $this->id && null !== $other->id) {
            return $this->id->equals($other->id);
        }

        return $this->equals($other);
    }

    public function withCoordinatesFromUnchangedAddress(self $original): self
    {
        if (null !== $this->latitude || !$this->hasSameIdentity($original) || !$this->equals($original)) {
            return $this;
        }

        return new self($this->country, $this->city, $this->street, $this->house, $this->enterprise, $original->latitude, $original->longitude, $this->id, $this->reference);
    }

    public function reconcileWithCatalog(self $catalog): self
    {
        if (!$this->equals($catalog)) {
            return new self($this->country, $this->city, $this->street, $this->house, $this->enterprise);
        }

        return $this->withCoordinatesFromUnchangedAddress($catalog);
    }

    public function hasSameIdentity(self $other): bool
    {
        return null === $this->id ? null === $other->id : $this->id->equals($other->id);
    }

    public function hasSameDescription(self $other): bool
    {
        return $this->equals($other) && $this->enterprise === $other->enterprise;
    }

    public function hasCoordinates(): bool
    {
        return null !== $this->latitude;
    }

    public function hasSameCoordinates(self $other): bool
    {
        return $this->latitude === $other->latitude && $this->longitude === $other->longitude;
    }

    /** Стабильный отпечаток отображаемых данных точки для проверки актуальности. */
    public function snapshotHash(): string
    {
        return hash('sha256', json_encode($this->jsonSerialize(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public function hasSameSnapshot(self $other): bool
    {
        return $this->hasSameIdentity($other)
            && $this->hasSameDescription($other)
            && $this->hasSameCoordinates($other);
    }

    public function withId(?Uuid $id): self
    {
        return new self($this->country, $this->city, $this->street, $this->house, $this->enterprise, $this->latitude, $this->longitude, $id, $this->reference);
    }

    public function withEnterprise(?string $enterprise): self
    {
        return new self($this->country, $this->city, $this->street, $this->house, $enterprise, $this->latitude, $this->longitude, $this->id, $this->reference);
    }

    public function toString(): string
    {
        return $this->name;
    }

    public function title(): string
    {
        return null === $this->enterprise ? $this->name : $this->name.', '.$this->enterprise;
    }

    /** @return array{id: ?string, country: string, city: ?array{name: string, type: ?string}, street: string, house: string, enterprise: ?string, latitude: ?float, longitude: ?float} */
    public function jsonSerialize(): array
    {
        return [
            'id' => null === $this->id ? null : (string) $this->id,
            'country' => $this->country,
            'city' => $this->city?->jsonSerialize(),
            'street' => $this->street,
            'house' => $this->house,
            'enterprise' => $this->enterprise,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        foreach (['country', 'street', 'house'] as $field) {
            if (!isset($data[$field]) || !is_string($data[$field])) {
                throw new AppException('Некорректные данные адреса точки маршрута.');
            }
        }
        $id = $data['id'] ?? null;
        if (null !== $id && (!is_string($id) || !Uuid::isValid($id))) {
            throw new AppException('Некорректный идентификатор точки маршрута.');
        }
        $enterprise = $data['enterprise'] ?? null;
        if (null !== $enterprise && !is_string($enterprise)) {
            throw new AppException('Некорректное предприятие точки маршрута.');
        }
        foreach (['latitude', 'longitude'] as $field) {
            if (isset($data[$field]) && !is_int($data[$field]) && !is_float($data[$field])) {
                throw new AppException('Некорректные координаты точки маршрута.');
            }
        }

        return new self(
            $data['country'],
            Settlement::fromArray($data['city'] ?? null),
            $data['street'],
            $data['house'],
            $enterprise,
            isset($data['latitude']) ? (float) $data['latitude'] : null,
            isset($data['longitude']) ? (float) $data['longitude'] : null,
            null === $id ? null : Uuid::fromString($id),
        );
    }
}
