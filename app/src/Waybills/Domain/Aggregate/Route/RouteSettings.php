<?php

declare(strict_types=1);

namespace App\Waybills\Domain\Aggregate\Route;

use App\Shared\Infrastructure\Exception\AppException;
use Symfony\Component\Uid\Uuid;

final readonly class RouteSettings
{
    /** @var list<Destination> */
    private array $destinations;

    public function __construct(public ?Location $base, Destination ...$destinations)
    {
        foreach ($destinations as $destination) {
            if (null !== $base && $base->samePlace($destination->location)) {
                throw new AppException('Направление не может совпадать с базовой точкой.');
            }
        }
        $this->destinations = $destinations;
    }

    /** @return list<Destination> */
    public function destinations(): array
    {
        return $this->destinations;
    }

    /** @return list<Location> */
    public function locations(): array
    {
        $locations = array_map(static fn (Destination $destination): Location => $destination->location, $this->destinations);
        if (null !== $this->base) {
            array_unshift($locations, $this->base);
        }

        return $locations;
    }

    public function baseForAutomaticRouting(): Location
    {
        $base = $this->base ?? throw new AppException('Для автоподбора укажите базовый адрес водителя.');
        if ([] === $this->destinations) {
            throw new AppException('Выберите хотя бы одно направление для автоматических поездок.');
        }

        return $base;
    }

    /** @return list<int> */
    public function destinationPositionsById(string ...$ids): array
    {
        $byId = [];
        foreach ($this->destinations as $position => $destination) {
            if (null !== $destination->location->id) {
                $byId[(string) $destination->location->id][] = $position;
            }
        }
        $positions = [];
        foreach ($ids as $id) {
            if (!Uuid::isValid($id)) {
                throw new AppException('Некорректный или повторный идентификатор направления.');
            }
            $uuid = Uuid::fromString($id);
            $id = (string) $uuid;
            if (isset($positions[$id])) {
                throw new AppException('Некорректный или повторный идентификатор направления.');
            }
            $matches = $byId[$id] ?? [];
            if (1 !== count($matches)) {
                throw new DestinationSelectionOutdatedException();
            }
            $positions[$id] = $matches[0];
        }

        return array_values($positions);
    }

    public function assertSelectedDestinationsHaveUniqueIds(self $selected): void
    {
        $ids = [];
        foreach ($selected->destinations as $destination) {
            if (null === $destination->location->id) {
                throw new DestinationSelectionOutdatedException();
            }
            $ids[] = (string) $destination->location->id;
        }

        $this->destinationPositionsById(...$ids);
    }

    /**
     * Возвращает новые настройки с теми же базой и выбранными по индексам направлениями,
     * не изменяя исходный объект.
     */
    public function onlyDestinations(int ...$indexes): self
    {
        $count = count($this->destinations);
        $selected = [];
        foreach ($indexes as $index) {
            if ($index < 0 || $index >= $count) {
                throw new AppException('Направление не найдено.');
            }
            if (isset($selected[$index])) {
                throw new AppException('Направление выбрано повторно.');
            }
            $selected[$index] = $this->destinations[$index];
        }

        return new self($this->base, ...$selected);
    }

    /**
     * Возвращает новые настройки со всеми направлениями, кроме перечисленных по индексам,
     * сохраняя порядок исходного списка и не изменяя исходный объект. Пустой набор
     * исключений эквивалентен всем направлениям.
     */
    public function exceptDestinations(int ...$indexes): self
    {
        $count = count($this->destinations);
        $excluded = [];
        foreach ($indexes as $index) {
            if ($index < 0 || $index >= $count) {
                throw new AppException('Направление не найдено.');
            }
            if (isset($excluded[$index])) {
                throw new AppException('Направление исключено повторно.');
            }
            $excluded[$index] = true;
        }

        $selected = [];
        foreach ($this->destinations as $index => $destination) {
            if (!isset($excluded[$index])) {
                $selected[] = $destination;
            }
        }

        return new self($this->base, ...$selected);
    }

    public function restoreCoordinatesForUnchangedLocation(Location $location): Location
    {
        $unchanged = $this->findUnchangedLocation($location);

        return null === $unchanged ? $location : $location->withCoordinatesFromUnchangedAddress($unchanged);
    }

    public function findUnchangedLocation(Location $location): ?Location
    {
        $matches = [];
        foreach ($this->locations() as $candidate) {
            if ($candidate->hasSameIdentity($location) && $candidate->equals($location)) {
                $matches[] = $candidate;
            }
        }

        $sameEnterprise = array_values(array_filter($matches, static fn (Location $candidate): bool => $candidate->enterprise === $location->enterprise));
        if ([] !== $sameEnterprise) {
            $first = $sameEnterprise[0];
            foreach ($sameEnterprise as $candidate) {
                if ($candidate->latitude !== $first->latitude || $candidate->longitude !== $first->longitude) {
                    return null;
                }
            }

            return $first;
        }

        return 1 === count($matches) ? $matches[0] : null;
    }
}
