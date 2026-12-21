<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\SymfonyApp\Kernel;

use Exponential\MultiKernel\Kernel\ForeignKernelInterface;
use Exponential\MultiKernel\Kernel\KernelFactoryInterface;
use Exponential\MultiKernel\Kernel\KernelMode;

/**
 * In-process Symfony applications. Options (instances.<name>.options):
 *   kernel_class: the application's kernel, e.g. 'Shop\Kernel' (never App\Kernel: that is the platform's)
 *   autoload:     { 'Shop\': src/ } PSR-4 prefixes of the application, relative to its root
 *   env:          { APP_SECRET: '%env(EXP_MKB_SHOP_APP_SECRET)%', DATABASE_URL: ... }
 *   strip_prefix: true to hand the application the path without the mount
 */
final class SymfonyAppKernelFactory implements KernelFactoryInterface
{
    public function supports(string $kernelType, KernelMode $mode, array $config): bool
    {
        return 'symfony-app' === $kernelType && KernelMode::InProcess === $mode;
    }

    public function create(string $name, array $config): ForeignKernelInterface
    {
        $root = rtrim((string) ($config['root'] ?? ''), '/');
        if ('' === $root) {
            throw new \LogicException(sprintf('Symfony app instance "%s" needs "root": the application directory.', $name));
        }
        $options = (array) ($config['options'] ?? []);
        $class = (string) ($options['kernel_class'] ?? '');
        if ('' === $class || 0 === strncmp(ltrim($class, '\\'), 'App\\', 4)) {
            throw new \LogicException(sprintf('Symfony app instance "%s" needs options.kernel_class outside the App namespace, which belongs to the platform.', $name));
        }
        $mount = null;
        if (!empty($config['public_base_url'])) {
            $path = rtrim((string) parse_url((string) $config['public_base_url'], PHP_URL_PATH), '/');
            $mount = '' === $path ? null : $path;
        }
        $autoload = [];
        foreach ((array) ($options['autoload'] ?? []) as $prefix => $dir) {
            $autoload[(string) $prefix] = $root . '/' . ltrim((string) $dir, '/');
        }

        return new SymfonyAppKernel($name, $root, $class, $autoload, array_map('strval', (array) ($options['env'] ?? [])), $mount, (bool) ($options['strip_prefix'] ?? false));
    }
}
