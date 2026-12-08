<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

use PHP_CodeSniffer\Standards\Generic\Sniffs\VersionControl\GitMergeConflictSniff;
use PhpCsFixer\FixerFactory;
use PhpCsFixer\RuleSet\RuleSet;
use SlevomatCodingStandard\Sniffs\Commenting\UselessFunctionDocCommentSniff;
use SlevomatCodingStandard\Sniffs\TypeHints\PropertyTypeHintSniff;
use Symplify\CodingStandard\Fixer\Commenting\RemoveUselessDefaultCommentFixer;
use Symplify\CodingStandard\Fixer\Spacing\StandaloneLinePromotedPropertyFixer;
use Symplify\EasyCodingStandard\Config\ECSConfig;

// Run composer phpcs (check) or composer phpcs-fix (fix).
// See documentation: https://github.com/easy-coding-standard/easy-coding-standard
// Always pass --no-blink: the experimental Go engine ECS picks by default ignores the
// sniff code skips below and fixes code differently from the PHP engine.

// PHP-CS-Fixer rules, in its own format: sets, then the rules whose configuration
// deviates from them. A rule given here replaces the set's configuration; false disables it.
// ECS has no PHP-CS-Fixer sets since version 13, so they are expanded below.
$phpCsFixerRules = [
    '@Symfony' => true,
    '@PhpCsFixer' => true,
    '@Symfony:risky' => true,

    'binary_operator_spaces' => ['operators' => ['=>' => 'single_space', '=' => 'single_space']],
    // @Symfony:risky removes the declaration; every file here declares it.
    'declare_strict_types' => ['strategy' => 'enforce'],
    'empty_loop_body' => ['style' => 'braces'],
    // @Symfony imports nothing.
    'global_namespace_import' => [
        'import_classes' => true,
        'import_constants' => true,
        'import_functions' => false,
    ],
    'no_trailing_comma_in_singleline' => [
        'elements' => ['arguments', 'array_destructuring', 'array', 'group_import'],
    ],
    'operator_linebreak' => ['only_booleans' => true],
    'ordered_class_elements' => ['order' => ['use_trait']],
    'phpdoc_line_span' => [
        'const' => 'multi',
        'method' => 'multi',
        'property' => 'multi',
        'case' => null,
        'class' => null,
        'function' => null,
    ],
    // Inline @var docblocks type variables for Psalm; never turn them into comments.
    'phpdoc_to_comment' => ['ignored_tags' => ['var']],
    'single_class_element_per_statement' => ['elements' => ['property']],
    'single_line_throw' => true,
    // @Symfony leaves less_and_greater undecided; we do not want Yoda there.
    'yoda_style' => ['equal' => true, 'identical' => true, 'less_and_greater' => false],

    'attribute_block_no_spaces' => false,
    'class_attributes_separation' => false,
    'explicit_string_variable' => false,
    'fopen_flags' => false,
    'increment_style' => false,
    'modern_serialization_methods' => false,
    'no_whitespace_in_empty_array' => false,
    'php_unit_internal_class' => false,
    'php_unit_test_class_requires_covers' => false,
    'phpdoc_no_duplicate_types' => false,
    'phpdoc_types_order' => false,
    'single_import_per_statement' => false,
    'single_line_comment_style' => false,
    'static_lambda' => false,
];

$rules = [
    GitMergeConflictSniff::class,
    UselessFunctionDocCommentSniff::class,
    PropertyTypeHintSniff::class,
    RemoveUselessDefaultCommentFixer::class,
    StandaloneLinePromotedPropertyFixer::class,
];
$configuredRules = [];

$fixerClasses = [];
foreach ((new FixerFactory())->registerBuiltInFixers()->getFixers() as $fixer) {
    $fixerClasses[$fixer->getName()] = $fixer::class;
}
foreach ((new RuleSet($phpCsFixerRules))->getRules() as $name => $configuration) {
    $fixerClass = $fixerClasses[$name];
    if (\is_array($configuration)) {
        $configuredRules[$fixerClass] = $configuration;
    } else {
        $rules[] = $fixerClass;
    }
}

$config = ECSConfig::configure()
    ->withPaths([
        __DIR__.'/src',
        __DIR__.'/tests/CoreBundle',
        __DIR__.'/tests/CourseBundle',
    ])
    ->withSkip([
        __DIR__.'/src/CoreBundle/Component/HTMLPurifier/Filter/AllowIframes.php',
        __DIR__.'/src/CoreBundle/Traits/Repository/*',
        __DIR__.'/src/CourseBundle/Component/*',
        __DIR__.'/src/CoreBundle/Entity/ResourceInterface.php',
        PropertyTypeHintSniff::class.'.'.PropertyTypeHintSniff::CODE_MISSING_TRAVERSABLE_TYPE_HINT_SPECIFICATION,
        PropertyTypeHintSniff::class.'.'.PropertyTypeHintSniff::CODE_MISSING_NATIVE_TYPE_HINT,
    ])
    // A full run over src/ + tests takes minutes; the cache brings a run with
    // few changed files down to seconds. Keep it inside the project so CI can
    // persist it between jobs.
    ->withCache(__DIR__.'/var/cache/ecs')
    ->withRules($rules)
;
foreach ($configuredRules as $fixerClass => $configuration) {
    $config->withConfiguredRule($fixerClass, $configuration);
}

return $config;
