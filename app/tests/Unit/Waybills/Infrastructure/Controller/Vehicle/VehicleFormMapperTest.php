<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Infrastructure\Controller\Vehicle;

use App\Shared\Infrastructure\Exception\AppException;
use App\Waybills\Application\DTO\LocationViewDTOTransformer;
use App\Waybills\Application\DTO\VehicleDTO;
use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\Settlement;
use App\Waybills\Domain\Aggregate\Route\SettlementType;
use App\Waybills\Domain\Aggregate\Vehicle\FuelType;
use App\Waybills\Domain\Aggregate\Vehicle\VehicleType;
use App\Waybills\Infrastructure\Controller\Vehicle\VehicleFormMapper;
use App\Waybills\Infrastructure\Mapper\LocationFormMapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VehicleFormMapperTest extends TestCase
{
    public function test_displays_saved_registration_number_in_uppercase(): void
    {
        $vehicle = new VehicleDTO('id', 'Модель', 'a123bc77', [], null, null, null, (new LocationViewDTOTransformer())->fromLocation(new Location('Россия', new Settlement('База', SettlementType::City), 'Транспортная', '1')));

        self::assertSame('A123BC77', (new VehicleFormMapper(new LocationFormMapper()))->vehicleInput($vehicle)['registrationNumber']);
    }

    public function test_create_command_preserves_initial_data_and_fuel_precision(): void
    {
        $mapper = new VehicleFormMapper(new LocationFormMapper());
        $input = array_replace($mapper->newVehicleInput(), [
            'model' => 'Модель', 'registrationNumber' => 'A123BC77',
            'initialAt' => '2026-01-02T10:30', 'initialCity' => 'Москва',
            'initialOdometer' => '123', 'initialFuelRemaining' => '30.00000000000000000001',
            'consumptionRate' => '8.5', 'vehicleType' => 'Легковой', 'defaultFuelType' => 'ДТ',
            'initialStreetType' => 'street', 'initialLatitude' => '0', 'initialLongitude' => '0',
        ]);

        $command = $mapper->createVehicleCommand($input, ['ДТ', 'АИ-95']);

        self::assertSame('Модель', $command->model);
        self::assertSame('A123BC77', $command->registrationNumber);
        self::assertSame('2026-01-02 10:30', $command->initialAt->format('Y-m-d H:i'));
        self::assertSame('Москва', $command->currentLocation->city?->name);
        self::assertSame(SettlementType::City, $command->currentLocation->city->type);
        self::assertSame('street', $command->currentLocation->streetType?->value);
        self::assertSame(0.0, $command->currentLocation->latitude);
        self::assertSame(0.0, $command->currentLocation->longitude);
        self::assertSame(123, $command->initialOdometer);
        self::assertSame('30.00000000000000000001', (string) $command->initialFuelRemaining);
        self::assertSame(8.5, $command->consumptionRate?->value());
        self::assertSame(VehicleType::Passenger, $command->vehicleType);
        self::assertSame(FuelType::Diesel, $command->defaultFuelType);
        self::assertSame([FuelType::Diesel, FuelType::Ai95], $command->fuelTypes);
    }

    public function test_update_command_uses_the_same_typed_fuel_fields(): void
    {
        $mapper = new VehicleFormMapper(new LocationFormMapper());
        $input = [
            'model' => 'Модель', 'registrationNumber' => 'A123BC77',
            'consumptionRate' => '8.5', 'defaultFuelType' => 'ДТ', 'vehicleType' => 'Грузовой',
        ];

        $command = $mapper->updateVehicleCommand('id', $input, ['ДТ', 'АИ-95']);

        self::assertSame('id', $command->id);
        self::assertSame('A123BC77', $command->registrationNumber);
        self::assertSame(8.5, $command->consumptionRate?->value());
        self::assertSame(VehicleType::Truck, $command->vehicleType);
        self::assertSame(FuelType::Diesel, $command->defaultFuelType);
        self::assertSame([FuelType::Diesel, FuelType::Ai95], $command->fuelTypes);
    }

    public function test_creation_requires_vehicle_type(): void
    {
        $mapper = new VehicleFormMapper(new LocationFormMapper());
        $input = array_replace($mapper->newVehicleInput(), [
            'model' => 'Модель', 'registrationNumber' => 'A123BC77',
            'initialAt' => '2026-01-02T10:30', 'initialCity' => 'Москва',
            'initialOdometer' => '123', 'initialFuelRemaining' => '30', 'vehicleType' => '',
        ]);

        $this->expectException(AppException::class);
        $this->expectExceptionMessage('Выберите тип автомобиля: легковой или грузовой.');
        $mapper->createVehicleCommand($input, ['АИ-95']);
    }

    #[DataProvider('invalidInputs')]
    public function test_rejects_invalid_form_representation(string $field, string $value, string $message): void
    {
        $mapper = new VehicleFormMapper(new LocationFormMapper());
        $input = array_replace($mapper->newVehicleInput(), [
            'model' => 'Модель', 'registrationNumber' => 'A123BC77',
            'initialAt' => '2026-01-02T10:30', 'initialCity' => 'Москва',
            'initialOdometer' => '123', 'initialFuelRemaining' => '30',
        ], [$field => $value]);

        $this->expectException(AppException::class);
        $this->expectExceptionMessage($message);
        $mapper->createVehicleCommand($input, ['АИ-95']);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function invalidInputs(): iterable
    {
        yield 'date' => ['initialAt', '2026-02-30T10:30', 'дату и время'];
        yield 'missing time' => ['initialAt', '2026-01-02', 'дату и время'];
        yield 'fuel' => ['initialFuelRemaining', 'тридцать', 'начальный остаток топлива'];
        yield 'odometer' => ['initialOdometer', 'много', 'целое показание одометра'];
        yield 'fractional odometer' => ['initialOdometer', '123.5', 'целое показание одометра'];
        yield 'fractional odometer with comma' => ['initialOdometer', '123,5', 'целое показание одометра'];
        yield 'fuel type' => ['defaultFuelType', 'дизель', 'допустимую марку топлива'];
        yield 'vehicle type' => ['vehicleType', 'Самолёт', 'допустимый тип автомобиля'];
        yield 'empty vehicle type' => ['vehicleType', '', 'Выберите тип автомобиля'];
    }
}
