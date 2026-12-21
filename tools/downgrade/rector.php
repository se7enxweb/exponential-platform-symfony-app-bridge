<?php

/**
 * How this bridge's 4.x branch (Exponential Platform DXP 4.6: Synergy 5.4, PHP 7.4 to 8.5) is made from 5.x
 * (the companion runs inside the foreign kernel's own PHP and is not downgraded):
 * Rector's downgrade sets down to PHP 7.4, PHPUnit attributes to annotations. Run it, then the
 * Symfony 5.4 API fixes that Rector does not know (see CHANGELOG), then the test suite on PHP 7.4.
 *
 *   rector process src tests bin --config tools/downgrade/rector.php
 */

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\DowngradePhp80\Rector\Class_\DowngradeAttributeToAnnotationRector;
use Rector\DowngradePhp80\ValueObject\DowngradeAttributeToAnnotation;
use Rector\Set\ValueObject\DowngradeLevelSetList;

return RectorConfig::configure()
    ->withSets([DowngradeLevelSetList::DOWN_TO_PHP_74])
    ->withConfiguredRule(DowngradeAttributeToAnnotationRector::class, [
        new DowngradeAttributeToAnnotation('PHPUnit\Framework\Attributes\DataProvider', 'dataProvider'),
        new DowngradeAttributeToAnnotation('PHPUnit\Framework\Attributes\RunInSeparateProcess', 'runInSeparateProcess'),
    ])
    ->withSkip([__DIR__ . '/rector.php', __DIR__ . '/../../companion']);
