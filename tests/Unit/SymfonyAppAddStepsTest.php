<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\SymfonyApp\Tests\Unit;

use Exponential\MultiKernel\Add\AddContext;
use Exponential\MultiKernel\Compatibility\CompatibilityChecker;
use Exponential\MultiKernel\SymfonyApp\Add\Skeleton;
use Exponential\MultiKernel\SymfonyApp\Add\SymfonyAppAddSteps;
use Exponential\MultiKernel\System\ComposerRunnerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class SymfonyAppAddStepsTest extends TestCase
{
    private string $project;
    /** @var list<list<string>> */
    private array $calls = [];

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . '/mkb-sa-add-' . bin2hex(random_bytes(4));
        (new Filesystem())->dumpFile($this->project . '/composer.json', '{"require": {}}');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->project);
    }

    /** @return array{0: list<\Exponential\MultiKernel\Add\AddStep>, 1: AddContext} */
    private function steps(string $mode): array
    {
        $calls = &$this->calls;
        $composer = new class($calls) implements ComposerRunnerInterface {
            /**
             * @var list<list<string>>
             */
            private array $calls;

            /** @param list<list<string>> $calls */
            public function __construct(array &$calls)
            {
                $this->calls = &$calls;
            }

            public function run(string $projectDir, array $arguments): void
            {
                $this->calls[] = $arguments;
                if ('create-project' === $arguments[0]) {
                    @mkdir($arguments[2] . '/public', 0777, true);
                    @mkdir($arguments[2] . '/bin', 0777, true);
                }
            }
        };
        $decision = (new CompatibilityChecker())->decide('6.x', 'symfony-app', '8', $mode);
        $context = new AddContext('shop', 'symfony-app', '8', '6.x', $decision, $this->project, 'www.example.com', 'mysql', ['kernel' => 'symfony-app', 'mode' => $decision->mode, 'public_base_url' => '/shop'], ['pool-user' => 'example']);

        return [(new SymfonyAppAddSteps($composer))->steps($context), $context];
    }

    public function testNamespaceIsNeverApp(): void
    {
        self::assertSame('MkbShop', Skeleton::namespaceFor('shop'));
        self::assertSame('MkbMyShop2', Skeleton::namespaceFor('my-shop_2'));
    }

    public function testInProcess(): void
    {
        [$steps, $context] = $this->steps('in-process');
        self::assertSame(['app', 'app-secret'], array_map(static fn ($s) => $s->name, $steps));
        foreach ($steps as $step) {
            ($step->apply)();
        }
        $app = $this->project . '/symfony-app/shop';
        self::assertFileExists($app . '/src/Kernel.php');
        self::assertStringContainsString('namespace MkbShop;', (string) file_get_contents($app . '/src/Kernel.php'));
        self::assertSame('MkbShop\\Kernel', $context->instance['options']['kernel_class']);
        self::assertSame(['MkbShop\\' => 'src/'], $context->instance['options']['autoload']);
        self::assertSame([], $this->calls, 'in-process installs nothing: the platform\'s Symfony is used');
        self::assertFileExists($this->project . '/var/multi-kernel/secrets/shop-app-secret');
        self::assertSame('0640', substr(sprintf('%o', fileperms($this->project . '/var/multi-kernel/secrets/shop-app-secret')), -4));
        ($steps[0]->rollback)();
        self::assertDirectoryDoesNotExist($app);
    }

    public function testProxy(): void
    {
        [$steps, $context] = $this->steps('proxy');
        self::assertSame(['project', 'proxy', 'app-secret'], array_map(static fn ($s) => $s->name, $steps));
        foreach ($steps as $step) {
            ($step->apply)();
        }
        $app = $this->project . '/symfony-app/shop';
        self::assertSame([['create-project', 'symfony/skeleton:^8.0', $app, '--no-scripts']], $this->calls);
        $subscriber = (string) file_get_contents($app . '/src/EventSubscriber/VerifyExponentialIdentity.php');
        self::assertStringContainsString('namespace App\\EventSubscriber;', $subscriber);
        self::assertFileExists($app . '/src/EventSubscriber/AssertionCheck.php');
        self::assertStringContainsString("#[Route('/up'", (string) file_get_contents($app . '/src/Controller/ExpMkbHealthController.php'));
        self::assertStringContainsString('APP_SECRET=', (string) file_get_contents($app . '/.env.local'));
        self::assertSame('fastcgi', $context->instance['transport']['type']);
        self::assertSame($app . '/public/index.php', $context->instance['transport']['script_filename']);
        self::assertSame('assertion', $context->instance['identity']['mode']);
        $keys = json_decode((string) file_get_contents($this->project . '/var/multi-kernel/secrets/shop-keys.json'), true);
        self::assertIsArray($keys);
        self::assertSame(32, \strlen((string) base64_decode((string) reset($keys), true)));
    }
}
