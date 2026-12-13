<?php

declare(strict_types=1);

// PHP-CS-Fixer configuration. Style baseline is PER-CS (PHP Evolving Coding Standard).
// Risky rules are allowed; each one must keep the behavior unchanged.

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

$finder = Finder::create()
    ->in([__DIR__ . '/packages', __DIR__ . '/tests'])
    ->name('*.php');

return (new Config())
    ->setRiskyAllowed(true)
    ->setRules([
        '@PER-CS' => true,
        'declare_strict_types' => true,
        'strict_param' => true,
        'no_unused_imports' => true,
    ])
    ->setFinder($finder);
