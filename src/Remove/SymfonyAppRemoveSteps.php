<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\SymfonyApp\Remove;

use Exponential\MultiKernel\Remove\RemoveContext;
use Exponential\MultiKernel\Remove\RemoveStepProviderInterface;

/**
 * The Symfony application's part of `exponential:kernel:remove --purge`: an application's database
 * is its own business (DATABASE_URL in its .env files), so it is named in the plan and left alone;
 * the application directory moves into the backup with the instance when it is inside the project.
 */
final class SymfonyAppRemoveSteps implements RemoveStepProviderInterface
{
    public function supports(string $kernel): bool
    {
        return 'symfony-app' === $kernel;
    }

    public function describe(RemoveContext $context): array
    {
        $lines = [];
        foreach (['.env.local', '.env'] as $file) {
            if (is_file($context->root() . '/' . $file) && false !== strpos((string) file_get_contents($context->root() . '/' . $file), 'DATABASE_URL')) {
                $lines[] = 'Symfony application database (DATABASE_URL in ' . $file . '): left as it is; back it up and empty it by hand.';
                break;
            }
        }
        if (!$context->insideProject($context->root())) {
            $lines[] = 'Symfony application in ' . $context->root() . ' (outside the project): left as it is, with its companion subscriber.';
        }

        return $lines;
    }

    public function removeSteps(RemoveContext $context): array
    {
        return [];
    }
}
