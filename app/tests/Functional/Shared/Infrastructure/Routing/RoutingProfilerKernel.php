<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\Infrastructure\Routing;

use App\Shared\Infrastructure\Kernel;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/** Включает настоящий HTTP-профайлер для проверки конфиденциальности маршрутов. */
final class RoutingProfilerKernel extends Kernel
{
    public function getCacheDir(): string
    {
        return parent::getCacheDir().'/routing-profiler';
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        parent::registerContainerConfiguration($loader);
        $loader->load(static function (ContainerBuilder $container): void {
            $container->loadFromExtension('framework', ['profiler' => ['enabled' => true]]);
        });
    }
}
