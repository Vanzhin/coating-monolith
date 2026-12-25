<?php

declare(strict_types=1);

namespace App\Tests\Unit\Waybills\Domain\Aggregate\Route;

use App\Waybills\Domain\Aggregate\Route\Location;
use App\Waybills\Domain\Aggregate\Route\RouteSettings;
use App\Waybills\Infrastructure\Security\HmacLocationSnapshotSigner;
use App\Waybills\Infrastructure\Security\HmacRouteSnapshotSigner;
use PHPUnit\Framework\TestCase;

final class HistoricalLocationCompatibilityTest extends TestCase
{
    public function test_historical_snapshot_and_signatures_remain_unchanged(): void
    {
        $json = '{"id":"018f0000-0000-7000-8000-000000000001","country":"Россия","city":{"name":"Москва","type":"city"},"street":"ул. Лесная","house":"2","enterprise":"Склад","latitude":0,"longitude":0}';
        $location = Location::fromArray(json_decode($json, true, flags: JSON_THROW_ON_ERROR));

        self::assertSame($json, json_encode($location, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        self::assertSame('Россия, г. Москва, ул. Лесная, 2', $location->toString());
        self::assertSame('b2b62ee7ace580522f2269e4210041cc928a2c60c53b6c37b9d53571273882a2', $location->snapshotHash());
        self::assertSame('eyJjb250ZXh0IjoiY29udGV4dCIsImxvY2F0aW9ucyI6eyIwMThmMDAwMC0wMDAwLTcwMDAtODAwMC0wMDAwMDAwMDAwMDEiOiJiMmI2MmVlN2FjZTU4MDUyMmYyMjY5ZTQyMTAwNDFjYzkyOGEyYzYwYzUzYjZjMzdiOWQ1MzU3MTI3Mzg4MmEyIn19.dd929986acaea8decd0ef24894beac5f07f4a0153aa6be6d09c2740e8e3021f9', (new HmacLocationSnapshotSigner('secret'))->sign('context', $location));
        self::assertSame('05e077a8e95b5f99249f3cccf8d81d13c5e3fb8d74f8e0e5de4fdf6ab8b887d7', (new HmacRouteSnapshotSigner('secret'))->sign('driver', new RouteSettings($location)));
    }
}
