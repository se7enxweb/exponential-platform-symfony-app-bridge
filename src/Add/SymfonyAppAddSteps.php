<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\SymfonyApp\Add;

use Exponential\MultiKernel\Add\AddContext;
use Exponential\MultiKernel\Add\AddStep;
use Exponential\MultiKernel\Add\AddStepProviderInterface;
use Exponential\MultiKernel\System\ComposerRunnerInterface;
use Exponential\MultiKernel\System\FpmPoolGenerator;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The Symfony application's part of `exponential:kernel:add symfony-app`.
 *
 * In-process: the application shares the platform's Symfony; a micro-kernel skeleton is created
 * under symfony-app/<name> in its own namespace (never App), with an APP_SECRET in a key file.
 * Proxy: the application gets its own Composer project and vendor/ (MKB-R02:
 * `composer create-project symfony/skeleton`), the companion subscriber is copied in, and the
 * PHP-FPM pool and signing key file are generated. Nothing is installed into system paths.
 */
final class SymfonyAppAddSteps implements AddStepProviderInterface
{
    /**
     * @readonly
     */
    private ComposerRunnerInterface $composer;
    /**
     * @readonly
     */
    private Filesystem $fs;

    public function __construct(ComposerRunnerInterface $composer, ?Filesystem $fs = null)
    {
        $fs ??= new Filesystem();
        $this->composer = $composer;
        $this->fs = $fs;
    }

    public function supports(string $kernel): bool
    {
        return 'symfony-app' === $kernel;
    }

    public function steps(AddContext $context): array
    {
        $name = $context->name;
        $project = rtrim($context->projectDir, '/');
        $app = $project . '/symfony-app/' . $name;
        $env = 'EXP_MKB_' . strtoupper((string) preg_replace('/[^a-z0-9]+/i', '_', $name));
        $secrets = $project . '/var/multi-kernel/secrets';
        $secretFile = $secrets . '/' . $name . '-app-secret';
        $constraint = preg_match('/^\d+(\.\d+)?$/', $context->version) ? '^' . $context->version . (false !== strpos($context->version, '.') ? '' : '.0') : $context->version;
        $namespace = Skeleton::namespaceFor($name);
        $fs = $this->fs;
        $composer = $this->composer;
        $steps = [];

        $context->instance['root'] = $app;
        $context->instance['options'] = [
            'strip_prefix' => true,
            'env' => ['APP_SECRET' => '%env(file:' . $env . '_APP_SECRET_FILE)%', 'APP_ENV' => 'prod', 'APP_DEBUG' => '0'],
        ];

        if (!$context->isProxy()) {
            $context->instance['options']['kernel_class'] = $namespace . '\\Kernel';
            $context->instance['options']['autoload'] = [$namespace . '\\' => 'src/'];
            $existed = is_dir($app);
            $steps[] = new AddStep(
                'app',
                sprintf('create the Symfony application skeleton in %s (namespace %s)', $app, $namespace),
                ['dir' => $app, 'exists' => $existed, 'kernel_class' => $namespace . '\\Kernel'],
                static function () use ($fs, $app, $existed, $namespace): void {
                    if ($existed) {
                        return;
                    }
                    $fs->dumpFile($app . '/src/Kernel.php', Skeleton::kernel($namespace));
                    $fs->mkdir([$app . '/var/cache', $app . '/var/log', $app . '/config']);
                },
                $existed ? null : static function () use ($fs, $app): void {
                    $fs->remove($app);
                },
            );
        } else {
            $existed = is_dir($app);
            $steps[] = new AddStep(
                'project',
                sprintf('composer create-project symfony/skeleton:%s %s --no-scripts (its own vendor/)', $constraint, $app),
                ['dir' => $app, 'exists' => $existed],
                static function () use ($composer, $project, $app, $constraint, $existed): void {
                    if (!$existed) {
                        $composer->run($project, ['create-project', 'symfony/skeleton:' . $constraint, $app, '--no-scripts']);
                    }
                },
                $existed ? null : static function () use ($fs, $app): void {
                    $fs->remove($app);
                },
            );
            $site = $context->site;
            $socket = FpmPoolGenerator::socketPath($site, $name);
            $user = (string) ($context->option('pool-user') ?? 'www-data');
            $keysFile = $secrets . '/' . $name . '-keys.json';
            $poolFile = $context->systemDir() . '/php-fpm-pool.conf';
            $pool = (new FpmPoolGenerator())->generate(
                FpmPoolGenerator::poolName($site, $name),
                $socket,
                $user,
                $user,
                (string) ($context->option('pool-listen-owner') ?? $user),
                [$app, $secrets, sys_get_temp_dir()],
                ['EXP_MKB_INSTANCE' => $name, 'EXP_MKB_KEYS_FILE' => $keysFile, 'EXP_MKB_USERS' => 'platform-master'],
            );
            $context->instance['options'] += array_filter(['pool_user' => $user, 'pool_php' => $context->option('pool-php')]);
            $context->instance['transport'] = ['type' => 'fastcgi', 'address' => 'unix://' . $socket, 'script_filename' => $app . '/public/index.php', 'script_name' => '/index.php'];
            $context->instance['identity'] = ['mode' => 'assertion', 'keys' => '%env(json:file:' . $env . '_KEYS_FILE)%'];
            $companion = \dirname(__DIR__, 2) . '/companion';
            $steps[] = new AddStep(
                'proxy',
                sprintf('write %s, the companion subscriber into %s/src/EventSubscriber, the health route /up, .env.local and the signing key file', $poolFile, $app),
                ['pool' => $poolFile, 'socket' => $socket, 'pool_user' => $user, 'keys_file' => $keysFile, 'env' => [$env . '_KEYS_FILE' => $keysFile]],
                static function () use ($fs, $poolFile, $pool, $app, $companion, $keysFile, $secretFile, $user): void {
                    $fs->dumpFile($poolFile, $pool);
                    foreach (['VerifyExponentialIdentity', 'AssertionCheck'] as $class) {
                        $code = (string) file_get_contents($companion . '/' . $class . '.php');
                        $fs->dumpFile($app . '/src/EventSubscriber/' . $class . '.php', str_replace('namespace Exponential\\MultiKernel\\SymfonyApp\\Companion;', 'namespace App\\EventSubscriber;', $code));
                    }
                    if (!is_file($app . '/src/Controller/ExpMkbHealthController.php')) {
                        $fs->dumpFile($app . '/src/Controller/ExpMkbHealthController.php', Skeleton::healthController());
                    }
                    if (!is_file($keysFile)) {
                        $fs->dumpFile($keysFile, (string) json_encode(['k' . date('Ymd') => base64_encode(random_bytes(32))]));
                        $fs->chmod($keysFile, 0640);
                    }
                    if (!is_file($secretFile)) {
                        $fs->dumpFile($secretFile, bin2hex(random_bytes(16)));
                        $fs->chmod($secretFile, 0640);
                    }
                    $fs->dumpFile($app . '/.env.local', "APP_ENV=prod\nAPP_DEBUG=0\nAPP_SECRET=" . trim((string) file_get_contents($secretFile)) . "\n");
                    $fs->chmod($app . '/.env.local', 0640);
                    if (\function_exists('posix_geteuid') && 0 === posix_geteuid()) {
                        @chgrp($keysFile, $user);
                        @chgrp($app . '/.env.local', $user);
                    }
                },
                static function () use ($fs, $poolFile): void {
                    $fs->remove($poolFile);
                },
            );
        }

        $steps[] = new AddStep(
            'app-secret',
            sprintf('write a new APP_SECRET to %s (0640)', $secretFile),
            ['file' => $secretFile, 'env' => [$env . '_APP_SECRET_FILE' => $secretFile]],
            static function () use ($fs, $secretFile): void {
                if (!is_file($secretFile)) {
                    $fs->dumpFile($secretFile, bin2hex(random_bytes(16)));
                    $fs->chmod($secretFile, 0640);
                }
            },
        );

        return $steps;
    }
}
