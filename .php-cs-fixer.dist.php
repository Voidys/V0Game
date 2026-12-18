<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

/*
 * Code style for all PHP code:
 * - PER Coding Style (@PER-CS)
 * - Short multi-line array formatting with aligned `=>` operators and trailing commas
 * - Vertical column alignment for multi-line parameter lists (both regular parameters
 *   and PHP 8 constructor-promoted properties)
 *
 * Usage: vendor/bin/php-cs-fixer fix   (inside DDEV: ddev exec vendor/bin/php-cs-fixer fix)
 */

require_once __DIR__ . '/tools/cs/MultilineArrayFixer.php';
require_once __DIR__ . '/tools/cs/ParameterAlignmentFixer.php';

$finder = (new PhpCsFixer\Finder())
    ->in([
        __DIR__ . '/src',
        __DIR__ . '/tests',
        __DIR__ . '/config',
        __DIR__ . '/install',
        __DIR__ . '/bin',
        __DIR__ . '/public',
        __DIR__ . '/tools/cs',
    ])
    ->name(['*.php', 'console'])
    ->notPath(['bundles.php', 'reference.php', 'preload.php']);

return (new PhpCsFixer\Config())
    ->registerCustomFixers([
        new V0Game\CodeStyle\MultilineArrayFixer(),
        new V0Game\CodeStyle\ParameterAlignmentFixer(),
    ])
    ->setRules([
        '@PER-CS'                           => true,
        'array_syntax'                      => ['syntax' => 'short'],
        'array_indentation'                 => true,
        'no_whitespace_before_comma_in_array' => true,
        'whitespace_after_comma_in_array'   => ['ensure_single_space' => true],
        'trim_array_spaces'                 => true,
        'no_trailing_comma_in_singleline'   => true,
        'trailing_comma_in_multiline'       => [
            'elements' => ['arrays', 'arguments', 'parameters', 'match'],
        ],
        'method_argument_space'             => [
            'on_multiline'                     => 'ensure_fully_multiline',
            'keep_multiple_spaces_after_comma' => false,
        ],
        'binary_operator_spaces'            => [
            'default'   => 'single_space',
            'operators' => [
                '=>' => 'align_single_space_minimal',
            ],
        ],
        'V0Game/multiline_array_formatting' => true,
        'V0Game/parameter_alignment'        => true,
    ])
    ->setFinder($finder);
