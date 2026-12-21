<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\SymfonyApp\Kernel;

use Composer\Autoload\ClassLoader;
use Exponential\MultiKernel\Kernel\ForeignKernelInterface;
use Exponential\MultiKernel\Kernel\KernelMode;
use Exponential\MultiKernel\Proxy\RoutePath;
use Exponential\MultiKernel\Runtime\StateGuard;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;

/**
 * A Symfony application running inside the platform's PHP process (WP0 gate "symfony-app-bundles":
 * Symfony 8 apps on DXP 6.x, Symfony 7 apps on 5.x). The application shares the platform's Symfony
 * (Synergy) and keeps its own kernel, container, cache and logs under its root.
 *
 * - Lazy: the kernel is created on first use; its PSR-4 prefixes join the platform's autoloader.
 * - The application's environment (APP_SECRET, DATABASE_URL ...) is set only inside the guard.
 * - Every call runs inside the bundle's StateGuard; the kernel stays booted between requests and
 *   reset() shuts it down (a fresh container on the next request).
 * - Platform session and login cookies are never handed to it.
 */
final class SymfonyAppKernel implements ForeignKernelInterface
{
    /**
     * @readonly
     */
    private string $name;
    /**
     * @readonly
     */
    private string $root;
    /**
     * @var class-string|string
     *
     * @readonly
     */
    private string $kernelClass;
    /**
     * @var array<string, string>
     *
     * @readonly
     */
    private array $autoload = [];
    /**
     * @var array<string, string>
     *
     * @readonly
     */
    private array $env = [];
    /**
     * @readonly
     */
    private ?string $mount = null;
    /**
     * @readonly
     */
    private bool $stripPrefix = false;
    /**
     * @var mixed[]
     */
    public const PLATFORM_COOKIES = ['PHPSESSID', 'eZSESSID*', 'IBX_SESSION_ID*', 'REMEMBERME', 'is_logged_in'];

    private ?KernelInterface $kernel = null;
    /**
     * @readonly
     */
    private StateGuard $guard;

    /**
     * @param class-string|string   $kernelClass
     * @param array<string, string> $autoload    PSR-4 prefix => absolute directory
     * @param array<string, string> $env
     */
    public function __construct(
        string $name,
        string $root,
        string $kernelClass,
        array $autoload = [],
        array $env = [],
        ?string $mount = null,
        bool $stripPrefix = false
    ) {
        $this->name = $name;
        $this->root = $root;
        $this->kernelClass = $kernelClass;
        $this->autoload = $autoload;
        $this->env = $env;
        $this->mount = $mount;
        $this->stripPrefix = $stripPrefix;
        $this->guard = new StateGuard($root, function (): void {
            foreach ($this->env as $key => $value) {
                $_SERVER[$key] = $_ENV[$key] = $value;
            }
        });
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getKernelType(): string
    {
        return 'symfony-app';
    }

    public function getMode(): string
    {
        return KernelMode::InProcess;
    }

    /**
     * @return mixed
     */
    public function runInside(callable $callback)
    {
        return $this->guard->run(function () use ($callback) {
            $this->boot();

            return $callback();
        });
    }

    public function matches(Request $request): bool
    {
        if (null !== $this->mount) {
            return RoutePath::under($this->mount, $request->getPathInfo());
        }

        return (bool) $this->runInside(function () use ($request): bool {
            // Symfony 3.4: a kernel's container is nullable.
            $container = $this->kernel()->getContainer();
            if (null === $container) {
                return false;
            }
            $router = $container->get('router');
            try {
                return \is_object($router) && method_exists($router, 'matchRequest') && [] !== $router->matchRequest(self::forApp($request, null, false));
            } catch (\Throwable $exception) {
                return false;
            }
        });
    }

    public function reset(): void
    {
        if (null === $this->kernel) {
            return;
        }
        $kernel = $this->kernel;
        $this->guard->run(static function () use ($kernel): void {
            $kernel->shutdown();
        });
        $this->kernel = null;
    }

    public function handle(Request $request): Response
    {
        $appRequest = self::forApp($request, $this->mount, $this->stripPrefix);

        return $this->runInside(function () use ($appRequest): Response {
            $kernel = $this->kernel();
            $response = $kernel->handle($appRequest, HttpKernelInterface::MASTER_REQUEST, true);
            if ($kernel instanceof TerminableInterface) {
                $kernel->terminate($appRequest, $response);
            }

            return $response;
        });
    }

    private function kernel(): KernelInterface
    {
        return $this->kernel ?? $this->boot();
    }

    private function boot(): KernelInterface
    {
        if (null !== $this->kernel) {
            return $this->kernel;
        }
        $loader = self::platformLoader();
        foreach ($this->autoload as $prefix => $dir) {
            ($nullsafeVariable1 = $loader) ? $nullsafeVariable1->addPsr4($prefix, $dir) : null;
        }
        $class = $this->kernelClass;
        if (!class_exists($class)) {
            throw new \RuntimeException(sprintf('The kernel class %s of "%s" (%s) is not autoloadable (options.autoload).', $class, $this->name, $this->root));
        }
        $env = (string) ($this->env['APP_ENV'] ?? 'prod');
        $kernel = new $class($env, \in_array(strtolower((string) ($this->env['APP_DEBUG'] ?? '0')), ['1', 'true'], true));
        if (!$kernel instanceof KernelInterface) {
            throw new \RuntimeException(sprintf('%s is not a Symfony kernel.', $class));
        }
        $kernel->boot();

        return $this->kernel = $kernel;
    }

    private static function platformLoader(): ?ClassLoader
    {
        foreach (spl_autoload_functions() ?: [] as $f) {
            if (\is_array($f) && $f[0] instanceof ClassLoader) {
                return $f[0];
            }
        }

        return null;
    }

    /** A copy of the request without platform cookies, and without the mount prefix when asked. */
    public static function forApp(Request $request, ?string $mount, bool $strip): Request
    {
        $copy = $request->duplicate();
        foreach (array_keys($copy->cookies->all()) as $cookie) {
            foreach (self::PLATFORM_COOKIES as $pattern) {
                if (0 === substr_compare($pattern, '*', -strlen('*')) ? 0 === strncmp((string) $cookie, substr($pattern, 0, -1), strlen(substr($pattern, 0, -1))) : $cookie === $pattern) {
                    $copy->cookies->remove((string) $cookie);
                }
            }
        }
        $copy->headers->remove('cookie');
        if ($strip && null !== $mount) {
            $uri = (string) $copy->server->get('REQUEST_URI', '/');
            $prefix = rtrim($mount, '/');
            if (0 === strncmp($uri, $prefix, strlen($prefix))) {
                $copy->server->set('REQUEST_URI', substr($uri, \strlen($prefix)) ?: '/');
            }
            $copy = $copy->duplicate(null, null, null, null, null, $copy->server->all());
        }

        return $copy;
    }
}
