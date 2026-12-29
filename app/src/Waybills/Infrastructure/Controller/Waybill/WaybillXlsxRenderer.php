<?php

declare(strict_types=1);

namespace App\Waybills\Infrastructure\Controller\Waybill;

use App\Shared\Domain\Templating\RenderData;
use App\Shared\Domain\Templating\RepeatValue;
use App\Shared\Domain\Templating\TemplateFile;
use App\Shared\Domain\Templating\TextValue;
use App\Shared\Infrastructure\Service\TemplateRendering;
use App\Waybills\Application\DTO\WaybillDTO;
use App\Waybills\Application\DTO\WaybillTripDetailsDTO;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

final readonly class WaybillXlsxRenderer
{
    public function __construct(private TemplateRendering $rendering)
    {
    }

    public function render(WaybillDTO $data, string $templatePath): Response
    {
        $fields = [
            'number' => (string) $data->number,
            'series' => '',
            'day' => $data->period->from->format('d'),
            'month' => $data->period->from->format('m'),
            'year' => $data->period->from->format('Y'),
            'period_start' => $data->period->from->format('d.m.Y'),
            'period_end' => $data->period->to->format('d.m.Y'),
            'vehicle_model' => $data->vehicleModel,
            'vehicle_type' => $data->vehicleType ?? '',
            'registration_number' => strtoupper($data->registrationNumber),
            'driver_name' => $data->driverName ?? '',
            'driver_short_name' => $data->driverShortName ?? '',
            'license_number' => $data->licenseNumber ?? '',
            'license_date' => $data->licenseIssuedAt?->format('d.m.Y') ?? '',
            'snils' => $data->snils ?? '',
            'odometer_start' => (string) $data->odometerStart,
            'odometer_end' => null === $data->odometerEnd ? '' : (string) $data->odometerEnd,
            'distance' => null === $data->distance ? '' : (string) $data->distance,
            'fuel_type' => implode(', ', $data->refueledFuelTypes),
            'fuel_refilled' => $data->fuelRefilled ?? '',
            'fuel_start' => $data->fuelStart,
            'fuel_end' => null === $data->fuelRemaining ? '' : (string) $data->fuelRemaining,
            'fuel_actual' => $data->fuelConsumed ?? '',
            'fuel_standard' => null === $data->fuelByNorm ? '' : (string) $data->fuelByNorm,
            'fuel_saved' => $data->fuelSaved ?? '',
            'fuel_excess' => $data->fuelExcess ?? '',
        ];
        $values = array_map(static fn (string $value): TextValue => new TextValue($value), $fields);
        $values['routes'] = new RepeatValue(array_map(static fn (WaybillTripDetailsDTO $segment): array => [
            'date' => $segment->trip->date->format('d.m.Y'),
            'odometer_start' => (string) $segment->odometerStart,
            'odometer_end' => (string) $segment->odometerEnd,
            'from' => $segment->departure->address,
            'to' => null === $segment->enterprise || '' === trim($segment->enterprise)
                ? $segment->trip->location->address : $segment->trip->location->title,
            'distance' => (string) $segment->trip->distance,
        ], $data->trips));
        $document = $this->rendering->render(new TemplateFile($templatePath), new RenderData($values));
        $response = new Response($document->content, headers: ['Content-Type' => $document->mimeType()]);
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            'путевой-лист-'.$data->number.'.'.$document->extension(),
            'waybill-'.$data->number.'.'.$document->extension(),
        ));

        return $response;
    }
}
