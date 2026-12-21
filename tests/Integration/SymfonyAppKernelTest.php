<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\SymfonyApp\Tests\Integration;

use Exponential\MultiKernel\Runtime\GlobalState;
use Exponential\MultiKernel\SymfonyApp\Add\Skeleton;
use Exponential\MultiKernel\SymfonyApp\Kernel\SymfonyAppKernelFactory;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Kernel;

/** The generated skeleton, in-process, against the real Symfony (a dev dependency of this package). */
final class SymfonyAppKernelTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testRequestsInProcess(): void
    {
        $root = sys_get_temp_dir() . '/mkb-sa-app-' . bin2hex(random_bytes(4));
        (new Filesystem())->dumpFile($root . '/src/Kernel.php', Skeleton::kernel('MkbShop'));
        try {
            $_SERVER['APP_ENV'] = 'platform';
            $before = GlobalState::capture();
            $kernel = (new SymfonyAppKernelFactory())->create('shop', [
                'root' => $root,
                'public_base_url' => 'https://www.example.com/shop',
                'options' => ['kernel_class' => 'MkbShop\\Kernel', 'autoload' => ['MkbShop\\' => 'src/'], 'strip_prefix' => true, 'env' => ['APP_SECRET' => str_repeat('s', 32), 'APP_ENV' => 'prod']],
            ]);

            $response = $kernel->handle(Request::create('https://www.example.com/shop/', 'GET', [], ['PHPSESSID' => 'platform']));
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame(['app' => 'MkbShop', 'symfony' => Kernel::VERSION], json_decode((string) $response->getContent(), true));
            self::assertSame(404, $kernel->handle(Request::create('https://www.example.com/shop/missing'))->getStatusCode());
            self::assertSame(200, $kernel->handle(Request::create('https://www.example.com/shop/up'))->getStatusCode());
            self::assertSame('platform', $_SERVER['APP_ENV'], 'the application\'s environment stays inside the guard');
            self::assertArrayNotHasKey('APP_SECRET', $_SERVER);
            self::assertSame([], $before->diff(GlobalState::capture()), 'platform state unchanged');
            self::assertDirectoryExists($root . '/var/cache/prod', 'the application keeps its own cache');

            $kernel->reset();
            self::assertSame(200, $kernel->handle(Request::create('https://www.example.com/shop/'))->getStatusCode(), 'a fresh container after reset()');
        } finally {
            (new Filesystem())->remove($root);
        }
    }
}
