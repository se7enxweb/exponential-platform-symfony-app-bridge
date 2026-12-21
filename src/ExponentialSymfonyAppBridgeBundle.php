<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\SymfonyApp;

use Exponential\MultiKernel\DependencyInjection\ExponentialMultiKernelExtension;
use Exponential\MultiKernel\SymfonyApp\Add\SymfonyAppAddSteps;
use Exponential\MultiKernel\SymfonyApp\Kernel\SymfonyAppKernelFactory;
use Exponential\MultiKernel\System\ComposerRunnerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Bundle\Bundle;

/** Symfony applications for the Multi-Kernel Bridge. Installed only by `exponential:kernel:add symfony-app`. */
final class ExponentialSymfonyAppBridgeBundle extends Bundle
{
    public function build(ContainerBuilder $container): void
    {
        $container->register(SymfonyAppKernelFactory::class)
            ->addTag(ExponentialMultiKernelExtension::FACTORY_TAG, ['priority' => 10]);
        $container->register(SymfonyAppAddSteps::class)
            ->setArguments([new Reference(ComposerRunnerInterface::class)])
            ->addTag(ExponentialMultiKernelExtension::ADD_STEP_TAG);
        $container->register(Run\SymfonyAppRunProvider::class)
            ->addTag(ExponentialMultiKernelExtension::RUN_TAG);
        $container->register(Remove\SymfonyAppRemoveSteps::class)->addTag(ExponentialMultiKernelExtension::REMOVE_STEP_TAG);
    }

    public function getPath(): string
    {
        return __DIR__;
    }
}
