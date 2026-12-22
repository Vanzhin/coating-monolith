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
    private bool $reference;

    public function __construct(
        string $country = self::DEFAULT_COUNTRY,
        Settlement|string|null $city = '',
        string $street = '',
        string $house = '',
        ?string $enterprise = null,
        public ?float $latitude = null,
        public ?float $longitude = null,
        public ?Uuid $id = null,
    ) {
        $country = trim($country);
        $city = is_string($city) || null === $city ? Settlement::fromArray($city) : $city;
        $street = (new Street($street))->name;
        $house = trim($house);
        self::assertValidCoordinates($latitude, $longitude);

        $enterprise = null === $enterprise ? null : trim($enterprise);
        $this->country = $country;
        $this->city = $city;
        $this->street = $street;
        $this->house = $house;
        $this->enterprise = '' === $enterprise ? null : $enterprise;
        $this->reference = false;
        $this->name = self::formatName($country, $city, $street, $house);
        $this->assertCompleteAddress();
    }

    private static function assertValidCoordinates(?float $latitude, ?float $longitude): void
    {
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
    }

    public function assertCompleteAddress(): void
    {
        if (1 === preg_match('/\A[\s\p{Z}]*\z/u', $this->country)) {
            throw new AppException('Укажите страну точки маршрута.');
        }
        if (null === $this->city || 1 === preg_match('/\A[\s\p{Z}]*\z/u', $this->city->name)) {
            throw new AppException('Укажите населённый пункт точки маршрута.');
        }
        if (null === $this->city->type) {
            throw new AppException('Укажите тип населённого пункта.');
        }
        new Street($this->street);
        if (1 === preg_match('/\A[\s\p{Z}]*\z/u', $this->house)) {
            throw new AppException('Укажите дом точки маршрута.');
        }
    }

    /** Проверяет адрес для записи и возвращает нормализованную копию, не меняя снимок. */
    public function validated(): self
    {
        $this->assertCompleteAddress();

        return new self(
            $this->country,
            null === $this->city ? null : new Settlement($this->city->name, $this->city->type),
            $this->street,
            $this->house,
            $this->enterprise,
            $this->latitude,
            $this->longitude,
            $this->id,
        );
    }

    private static function formatName(string $country, ?Settlement $city, string $street, string $house): string
    {
        return implode(', ', array_filter([$country, $city?->toString(), $street, $house], static fn (?string $part): bool => null !== $part && '' !== $part));
    }

    private static function restoreSettlement(mixed $data): ?Settlement
    {
        if (null === $data || '' === $data) {
            return null;
        }
        if (is_string($data)) {
            $data = ['name' => $data, 'type' => null];
        }
        if (!is_array($data) || !isset($data['name']) || !is_string($data['name'])) {
            throw new AppException('Некорректные данные населённого пункта.');
        }
        $type = $data['type'] ?? null;
        if (null !== $type && (!is_string($type) || null === SettlementType::tryFrom($type))) {
            throw new AppException('Некорректный тип населённого пункта.');
        }

        // Конструктор Settlement обрезает пробелы и отклоняет пустое имя,
        // поэтому для неизменного чтения исторического снимка его нельзя вызывать.
        $class = new \ReflectionClass(Settlement::class);
        $city = $class->newInstanceWithoutConstructor();
        $class->getProperty('name')->setValue($city, $data['name']);
        $class->getProperty('type')->setValue($city, null === $type ? null : SettlementType::from($type));

        return $city;
    }

    /** Восстановление снимка не применяет правила создания нового адреса. */
    private static function restore(string $country, ?Settlement $city, string $street, string $house, ?string $enterprise, ?float $latitude, ?float $longitude, ?Uuid $id, bool $reference = false): self
    {
        self::assertValidCoordinates($latitude, $longitude);
        $class = new \ReflectionClass(self::class);
        $location = $class->newInstanceWithoutConstructor();
        $properties = [
            'country' => $country,
            'city' => $city,
            'street' => $street,
            'house' => $house,
            'enterprise' => $enterprise,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'id' => $id,
            'reference' => $reference,
            'name' => self::formatName($country, $city, $street, $house),
        ];
        foreach ($properties as $name => $value) {
            $class->getProperty($name)->setValue($location, $value);
        }

        return $location;
    }

    /**
     * Ссылка на точку справочника без адресных данных: значение адреса берётся из
     * актуальной записи Locations при чтении и сохранении. Такой объект нельзя
     * показывать пользователю и нельзя сохранять как снимок.
     */
    public static function reference(Uuid $id): self
    {
        return self::restore('', null, '', '', null, null, null, $id, true);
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

        return self::restore($this->country, $this->city, $this->street, $this->house, $this->enterprise, $original->latitude, $original->longitude, $this->id, $this->reference);
    }

    public function reconcileWithCatalog(self $catalog): self
    {
        if (!$this->equals($catalog)) {
            return self::restore($this->country, $this->city, $this->street, $this->house, $this->enterprise, null, null, null, $this->reference);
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
        return self::restore($this->country, $this->city, $this->street, $this->house, $this->enterprise, $this->latitude, $this->longitude, $id, $this->reference);
    }

    public function withEnterprise(?string $enterprise): self
    {
        $enterprise = null === $enterprise ? null : trim($enterprise);

        return self::restore($this->country, $this->city, $this->street, $this->house, '' === $enterprise ? null : $enterprise, $this->latitude, $this->longitude, $this->id, $this->reference);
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

        return self::restore(
            $data['country'],
            self::restoreSettlement($data['city'] ?? null),
            $data['street'],
            $data['house'],
            $enterprise,
            isset($data['latitude']) ? (float) $data['latitude'] : null,
            isset($data['longitude']) ? (float) $data['longitude'] : null,
            null === $id ? null : Uuid::fromString($id),
        );
    }
}
