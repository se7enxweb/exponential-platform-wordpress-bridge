<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\WordPress;

use Exponential\MultiKernel\DependencyInjection\ExponentialMultiKernelExtension;
use Exponential\MultiKernel\System\ComposerRunnerInterface;
use Exponential\MultiKernel\System\TablePrefixCheckerInterface;
use Exponential\MultiKernel\WordPress\Add\WordPressAddSteps;
use Exponential\MultiKernel\WordPress\Kernel\WordPressKernelFactory;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\Bundle;

/** WordPress 6.x for the Multi-Kernel Bridge. Installed only by `exponential:kernel:add wordpress`. */
final class ExponentialWordPressBridgeBundle extends Bundle
{
    public function build(ContainerBuilder $container): void
    {
        $container->register(WordPressKernelFactory::class)
            ->addTag(ExponentialMultiKernelExtension::FACTORY_TAG, ['priority' => 10]);
        $container->register(WordPressAddSteps::class)
            ->setArguments([
                new Reference(ComposerRunnerInterface::class),
                new Reference(TablePrefixCheckerInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ])
            ->addTag(ExponentialMultiKernelExtension::ADD_STEP_TAG);
        $container->register(\Exponential\MultiKernel\WordPress\Run\WordPressRunProvider::class)
            ->addTag(ExponentialMultiKernelExtension::RUN_TAG);
        $container->register(\Exponential\MultiKernel\WordPress\Remove\WordPressRemoveSteps::class)->addTag(ExponentialMultiKernelExtension::REMOVE_STEP_TAG);
    }

    public function getPath(): string
    {
        return __DIR__;
    }
}
