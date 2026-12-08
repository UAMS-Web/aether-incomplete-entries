<?php

declare(strict_types=1);

use UAMSWeb\Aether\IncompleteEntries\Services\EntryValidation\EntryValidationResult;
use UAMSWeb\Aether\IncompleteEntries\Services\EntryValidation\EntryValidator;
use UAMSWeb\Aether\IncompleteEntries\Tests\Support\Arch\DebugCallFixture;

/**
 * Structural rules for the add-on's source, each paired with a control that shows its
 * matcher sees a known violation (UAMS-Web/aether-incomplete-entries#125). `arch()` reads
 * direct references only: a class name built in a string is not seen, which is why the
 * `App\` boundary stays with `NoAppImportsTest`'s text sweep.
 *
 * @command  vendor/bin/pest tests/Unit/ArchitectureTest.php
 */

/**
 * The debug and dump functions shipped code must not call.
 */
const DEBUG_FUNCTIONS = ['dd', 'dump', 'ray', 'var_dump', 'var_export', 'print_r', 'debug_print_backtrace', 'phpinfo', 'xdebug_break'];

arch('the host-facing contracts use no framework class')
    ->expect('UAMSWeb\Aether\IncompleteEntries\Contracts')
    ->not->toUse(['Illuminate', 'Statamic']);

// Controls: the boundary check sees a Laravel class and a Statamic class where each is used
arch('the contracts check sees a Laravel class where one is used')
    ->expect(EntryValidationResult::class)
    ->toUse('Illuminate');

arch('the contracts check sees a Statamic class where one is used')
    ->expect(EntryValidator::class)
    ->toUse('Statamic');

arch('the add-on calls no debug or dump function')
    ->expect('UAMSWeb\Aether\IncompleteEntries')
    ->not->toUse(DEBUG_FUNCTIONS);

// Control: the check sees a debug call in a fixture that makes one
arch('the debug check sees a debug call where one is made')
    ->expect(DebugCallFixture::class)
    ->toUse('var_dump');
