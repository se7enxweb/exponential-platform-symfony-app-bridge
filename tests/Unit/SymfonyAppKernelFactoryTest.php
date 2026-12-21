<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\SymfonyApp\Tests\Unit;

use Exponential\MultiKernel\Kernel\KernelMode;
use Exponential\MultiKernel\SymfonyApp\Kernel\SymfonyAppKernel;
use Exponential\MultiKernel\SymfonyApp\Kernel\SymfonyAppKernelFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class SymfonyAppKernelFactoryTest extends TestCase
{
    public function testSupportsOnlyInProcessSymfonyApps(): void
    {
        $f = new SymfonyAppKernelFactory();
        self::assertTrue($f->supports('symfony-app', KernelMode::InProcess, []));
        self::assertFalse($f->supports('symfony-app', KernelMode::Proxy, []));
        self::assertFalse($f->supports('laravel', KernelMode::InProcess, []));
    }

    public function testRefusesThePlatformsNamespace(): void
    {
        $this->expectExceptionMessage('outside the App namespace');
        (new SymfonyAppKernelFactory())->create('shop', ['root' => '/srv/app', 'options' => ['kernel_class' => 'App\\Kernel']]);
    }

    public function testRefusesAMissingRoot(): void
    {
        $this->expectExceptionMessage('needs "root"');
        (new SymfonyAppKernelFactory())->create('shop', ['options' => ['kernel_class' => 'Shop\\Kernel']]);
    }

    public function testCreates(): void
    {
        $k = (new SymfonyAppKernelFactory())->create('shop', ['root' => '/srv/app', 'public_base_url' => 'https://www.example.com/shop', 'options' => ['kernel_class' => 'Shop\\Kernel']]);
        self::assertSame('symfony-app', $k->getKernelType());
        self::assertSame(KernelMode::InProcess, $k->getMode());
        self::assertTrue($k->matches(Request::create('https://www.example.com/shop/cart')));
        self::assertFalse($k->matches(Request::create('https://www.example.com/blog')));
    }

    public function testPlatformCookiesNeverReachTheApplication(): void
    {
        $r = Request::create('https://www.example.com/shop/cart?x=1', 'GET', [], ['PHPSESSID' => 'p', 'eZSESSID9' => 'l', 'IBX_SESSION_ID_abc' => 'i', 'REMEMBERME' => 'r', 'shop_session' => 's']);
        $copy = SymfonyAppKernel::forApp($r, '/shop', true);
        self::assertSame(['shop_session' => 's'], $copy->cookies->all());
        self::assertSame('/cart', $copy->getPathInfo());
        self::assertSame('1', $copy->query->get('x'));
        self::assertSame('/shop/cart', $r->getPathInfo(), 'the platform request is untouched');
    }
}
