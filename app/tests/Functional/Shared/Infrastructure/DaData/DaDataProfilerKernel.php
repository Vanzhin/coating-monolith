<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\Infrastructure\DaData;

use App\Shared\Infrastructure\Kernel;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/** Включает настоящий HTTP-профайлер только для проверок конфиденциальности DaData. */
final class DaDataProfilerKernel extends Kernel
{
    public function getCacheDir(): string
    {
        return parent::getCacheDir().'/dadata-profiler';
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        parent::registerContainerConfiguration($loader);
        $loader->load(static function (ContainerBuilder $container): void {
            $container->loadFromExtension('framework', ['profiler' => ['enabled' => true]]);
        });
    }
}
