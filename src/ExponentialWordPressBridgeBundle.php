<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\WordPress;

use Exponential\MultiKernel\DependencyInjection\ExponentialMultiKernelExtension;
use Exponential\MultiKernel\WordPress\Kernel\WordPressKernelFactory;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\Bundle;

/** WordPress 6.x for the Multi-Kernel Bridge. Installed only by `exponential:kernel:add wordpress`. */
final class ExponentialWordPressBridgeBundle extends Bundle
{
    public function build(ContainerBuilder $container): void
    {
        $container->register(WordPressKernelFactory::class)
            ->addTag(ExponentialMultiKernelExtension::FACTORY_TAG, ['priority' => 10]);
    }

    public function getPath(): string
    {
        return __DIR__;
    }
}
