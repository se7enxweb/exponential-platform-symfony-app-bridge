<?php

// Coding standard: Symfony's, as the code base is written; checked in CI with --dry-run.
// This branch runs on PHP 7.4, so the rules keep to its syntax.
$finder = PhpCsFixer\Finder::create()
    ->in([__DIR__ . '/src', __DIR__ . '/tests'])
    ->exclude(['Fixtures']);

return (new PhpCsFixer\Config())
    ->setRiskyAllowed(false)
    ->setRules([
        '@Symfony' => true,
        'concat_space' => ['spacing' => 'one'],
        'yoda_style' => true,
        'no_superfluous_phpdoc_tags' => ['allow_mixed' => true],
        'phpdoc_to_comment' => false,
        'single_line_throw' => false,
        'global_namespace_import' => false,
        // PHP 7.4: no trailing comma after the last parameter.
        'trailing_comma_in_multiline' => ['elements' => ['arrays', 'arguments']],
    ])
    ->setFinder($finder)
    ->setCacheFile(__DIR__ . '/var/php-cs-fixer.cache');
