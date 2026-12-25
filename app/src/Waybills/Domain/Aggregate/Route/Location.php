<?php

declare(strict_types=1);

namespace App\Waybills\Domain\Aggregate\Route;

use App\Shared\Infrastructure\Exception\AppException;
use Symfony\Component\Uid\Uuid;

final readonly class Location implements \JsonSerializable
{
    public const string DEFAULT_COUNTRY = 'Россия';
    private const int MAX_HOUSE_LENGTH = 25;
    private const int MAX_ADDRESS_FIELD_LENGTH = 255;

    public string $name;
    public string $country;
    public ?Settlement $city;
    public string $street;
    public ?StreetType $streetType;
    public string $house;
    public ?string $enterprise;
    public ?float $latitude;
    public ?float $longitude;
    private bool $reference;
    private bool $streetTypeProvided;
    private bool $coordinatesProvided;
    /** @var array<string, true> */
    private array $omittedFields;

    public function __construct(
        string $country = self::DEFAULT_COUNTRY,
        Settlement|string|null $city = '',
        string $street = '',
        string $house = '',
        string|OmittedField|null $enterprise = OmittedField::Value,
        float|OmittedCoordinate|null $latitude = OmittedCoordinate::Value,
        float|OmittedCoordinate|null $longitude = OmittedCoordinate::Value,
        public ?Uuid $id = null,
        ?StreetType $streetType = null,
    ) {
        $country = trim($country);
        if (mb_strlen($country) > self::MAX_ADDRESS_FIELD_LENGTH) {
            throw new AppException('Страна точки маршрута не должна превышать 255 символов.');
        }
        $city = is_string($city) || null === $city ? Settlement::fromArray($city) : $city;
        $street = (new Street($street))->name;
        $house = trim($house);
        if (mb_strlen($house) > self::MAX_HOUSE_LENGTH) {
            throw new AppException('Дом точки маршрута не должен превышать 25 символов.');
        }
        $latitudeOmitted = $latitude instanceof OmittedCoordinate;
        $longitudeOmitted = $longitude instanceof OmittedCoordinate;
        if ($latitudeOmitted !== $longitudeOmitted) {
            throw new AppException('Укажите и широту, и долготу.');
        }
        $latitude = $latitudeOmitted ? null : $latitude;
        $longitude = $longitudeOmitted ? null : $longitude;
        self::assertValidCoordinates($latitude, $longitude);

        $enterpriseOmitted = $enterprise instanceof OmittedField;
        $enterprise = $enterpriseOmitted || null === $enterprise ? null : trim($enterprise);
        self::assertEnterpriseLength($enterprise);
        $this->country = $country;
        $this->city = $city;
        $this->street = $street;
        $this->streetType = $streetType;
        $this->house = $house;
        $this->enterprise = '' === $enterprise ? null : $enterprise;
        $this->latitude = $latitude;
        $this->longitude = $longitude;
        $this->reference = false;
        $this->streetTypeProvided = func_num_args() >= 9;
        $this->coordinatesProvided = !$latitudeOmitted;
        $this->omittedFields = self::missingFields($enterpriseOmitted ? [] : ['enterprise' => null], 'enterprise');
        $this->name = self::formatName($country, $city, $street, $house, $this->streetType);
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

        $validated = new self(
            $this->country,
            null === $this->city ? null : new Settlement($this->city->name, $this->city->type),
            $this->street,
            $this->house,
            $this->enterprise,
            $this->latitude,
            $this->longitude,
            $this->id,
            $this->streetType,
        );

        return self::restore($validated->country, $validated->city, $validated->street, $validated->house, $validated->enterprise, $validated->latitude, $validated->longitude, $validated->id, $validated->reference, $validated->streetType, $this->streetTypeProvided, $this->coordinatesProvided, $this->omittedFields);
    }

    private static function formatName(string $country, ?Settlement $city, string $street, string $house, ?StreetType $streetType): string
    {
        if (null !== $streetType) {
            $street = $streetType->abbreviation().' '.$street;
            $house = '' === $house ? '' : 'д. '.$house;
        }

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

    /**
     * Восстановление снимка не применяет правила создания нового адреса.
     *
     * @param array<string, true> $omittedFields
     */
    private static function restore(string $country, ?Settlement $city, string $street, string $house, ?string $enterprise, ?float $latitude, ?float $longitude, ?Uuid $id, bool $reference = false, ?StreetType $streetType = null, bool $streetTypeProvided = true, bool $coordinatesProvided = true, array $omittedFields = []): self
    {
        self::assertValidCoordinates($latitude, $longitude);
        $class = new \ReflectionClass(self::class);
        $location = $class->newInstanceWithoutConstructor();
        $properties = [
            'country' => $country,
            'city' => $city,
            'street' => $street,
            'streetType' => $streetType,
            'house' => $house,
            'enterprise' => $enterprise,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'id' => $id,
            'reference' => $reference,
            'streetTypeProvided' => $streetTypeProvided,
            'coordinatesProvided' => $coordinatesProvided,
            'omittedFields' => $omittedFields,
            'name' => self::formatName($country, $city, $street, $house, $streetType),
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
            && $this->streetType === $other->streetType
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

        return self::restore($this->country, $this->city, $this->street, $this->house, $this->enterprise, $original->latitude, $original->longitude, $this->id, $this->reference, $this->streetType, $this->streetTypeProvided, $this->coordinatesProvided, $this->omittedFields);
    }

    /** Восстанавливает не переданные клиентом поля из заблокированной записи. */
    public function withOmittedFieldsFrom(self $current, ?bool $coordinatesProvided = null): self
    {
        $city = $this->city;
        if (isset($this->omittedFields['city'])) {
            $city = null === $current->city ? null : self::restoreSettlement([
                'name' => $current->city->name,
                'type' => isset($this->omittedFields['cityType']) ? $current->city->type?->value : $this->city?->type?->value,
            ]);
        } elseif (null !== $city && isset($this->omittedFields['cityType'])) {
            $city = self::restoreSettlement(['name' => $city->name, 'type' => $current->city?->type?->value]);
        }

        return self::restore(
            isset($this->omittedFields['country']) ? $current->country : $this->country,
            $city,
            isset($this->omittedFields['street']) ? $current->street : $this->street,
            isset($this->omittedFields['house']) ? $current->house : $this->house,
            isset($this->omittedFields['enterprise']) ? $current->enterprise : $this->enterprise,
            ($coordinatesProvided ?? $this->coordinatesProvided) ? $this->latitude : $current->latitude,
            ($coordinatesProvided ?? $this->coordinatesProvided) ? $this->longitude : $current->longitude,
            $this->id, $this->reference,
            $this->streetTypeProvided ? $this->streetType : $current->streetType,
        );
    }

    public function reconcileWithCatalog(self $catalog): self
    {
        if (!$this->equals($catalog)) {
            return self::restore($this->country, $this->city, $this->street, $this->house, $this->enterprise, null, null, null, $this->reference, $this->streetType);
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
        return self::restore($this->country, $this->city, $this->street, $this->house, $this->enterprise, $this->latitude, $this->longitude, $id, $this->reference, $this->streetType, $this->streetTypeProvided, $this->coordinatesProvided, $this->omittedFields);
    }

    public function withEnterprise(?string $enterprise): self
    {
        $enterprise = null === $enterprise ? null : trim($enterprise);
        self::assertEnterpriseLength($enterprise);

        $omittedFields = $this->omittedFields;
        unset($omittedFields['enterprise']);

        return self::restore($this->country, $this->city, $this->street, $this->house, '' === $enterprise ? null : $enterprise, $this->latitude, $this->longitude, $this->id, $this->reference, $this->streetType, $this->streetTypeProvided, $this->coordinatesProvided, $omittedFields);
    }

    public function assertValidEnterprise(): void
    {
        self::assertEnterpriseLength($this->enterprise);
    }

    private static function assertEnterpriseLength(?string $enterprise): void
    {
        if (null !== $enterprise && mb_strlen($enterprise) > self::MAX_ADDRESS_FIELD_LENGTH) {
            throw new AppException('Предприятие точки маршрута не должно превышать 255 символов.');
        }
    }

    public function toString(): string
    {
        return $this->name;
    }

    public function title(): string
    {
        return null === $this->enterprise ? $this->name : $this->name.', '.$this->enterprise;
    }

    /** @return array{id: ?string, country: string, city: ?array{name: string, type: ?string}, street: string, house: string, enterprise: ?string, latitude: ?float, longitude: ?float, streetType?: string} */
    public function jsonSerialize(): array
    {
        $data = [
            'id' => null === $this->id ? null : (string) $this->id,
            'country' => $this->country,
            'city' => $this->city?->jsonSerialize(),
            'street' => $this->street,
            'house' => $this->house,
            'enterprise' => $this->enterprise,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
        ];

        if (null !== $this->streetType) {
            $data['streetType'] = $this->streetType->value;
        }

        return $data;
    }

    /**
     * Ввод формы может содержать только часть полей существующей точки.
     *
     * @param array<string, mixed> $data
     */
    public static function fromInputArray(array $data): self
    {
        $omitted = self::missingFields($data, 'country', 'city', 'cityType', 'street', 'house', 'enterprise');
        $city = $data['city'] ?? null;
        if (is_array($city) && array_key_exists('type', $city) && isset($omitted['cityType'])) {
            unset($omitted['cityType']);
        }
        if (array_key_exists('cityType', $data)) {
            $type = $data['cityType'];
            if (null !== $type && (!is_string($type) || null === SettlementType::tryFrom($type))) {
                throw new AppException('Некорректный тип населённого пункта.');
            }
            if (!array_key_exists('city', $data)) {
                $city = ['name' => '', 'type' => $type];
            } elseif (null !== $city && '' !== $city) {
                $city = is_array($city) ? [...$city, 'type' => $type] : ['name' => $city, 'type' => $type];
            }
        }
        $address = self::fromArray([
            ...$data,
            'country' => $data['country'] ?? self::DEFAULT_COUNTRY,
            'city' => $city,
            'street' => $data['street'] ?? '',
            'house' => $data['house'] ?? '',
        ]);

        return self::restore($address->country, $address->city, $address->street, $address->house, $address->enterprise, $address->latitude, $address->longitude, $address->id, $address->reference, $address->streetType, $address->streetTypeProvided, $address->coordinatesProvided, $omitted);
    }

    /** @param array<string, mixed> $data
     *  @return array<string, true> */
    private static function missingFields(array $data, string ...$fields): array
    {
        $missing = [];
        foreach ($fields as $field) {
            if (!array_key_exists($field, $data)) {
                $missing[$field] = true;
            }
        }

        return $missing;
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        if (array_key_exists('latitude', $data) !== array_key_exists('longitude', $data)) {
            throw new AppException('Укажите и широту, и долготу.');
        }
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
        $streetType = $data['streetType'] ?? null;
        if (null !== $streetType && (!is_string($streetType) || null === StreetType::tryFrom($streetType))) {
            throw new AppException('Некорректный тип улицы точки маршрута.');
        }
        foreach (['latitude', 'longitude'] as $field) {
            if (isset($data[$field]) && !is_int($data[$field]) && !is_float($data[$field])) {
                throw new AppException('Некорректные координаты точки маршрута.');
            }
        }

        $omittedFields = self::missingFields($data, 'enterprise', 'city');
        $cityData = $data['city'] ?? null;
        if (!is_array($cityData) || !array_key_exists('type', $cityData)) {
            $omittedFields['cityType'] = true;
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
            streetType: null === $streetType ? null : StreetType::from($streetType),
            streetTypeProvided: array_key_exists('streetType', $data),
            coordinatesProvided: array_key_exists('latitude', $data),
            omittedFields: $omittedFields,
        );
    }
}
