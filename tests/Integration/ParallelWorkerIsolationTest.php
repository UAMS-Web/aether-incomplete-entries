<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;
use Statamic\Addons\Manifest;
use Statamic\Facades\Search;
use Statamic\Search\Comb\Index as CombIndex;
use UAMSWeb\Aether\IncompleteEntries\Tests\TestCase;

/**
 * Files a parallel worker writes outside its own throwaway directories are kept apart per
 * worker, so no two workers race to create the same directory.
 *
 * @command  vendor/bin/pest tests/Integration/ParallelWorkerIsolationTest.php
 */
it('names a search index directory per worker token', function (mixed $token, ?string $suffix): void {
    // Resolve the directory for the token
    $path = TestCase::searchIndexPath($token);

    // Expect no directory without a usable token
    if ($suffix === null) {
        expect($path)->toBeNull();

        return;
    }

    // Expect a directory ending in the token
    Assert::assertIsString($path);
    expect(str_ends_with(str_replace('\\', '/', $path), $suffix))->toBeTrue();
})->with([
    'string token' => ['4', 'statamic/search-4'],
    'integer token' => [7, 'statamic/search-7'],
    'no token' => [null, null],
    'array token' => [['4'], null],
]);

it('keeps two worker tokens on different search index directories', function (): void {
    // Expect no shared directory for two workers, the race this isolation removes
    expect(TestCase::searchIndexPath('1'))->not->toBe(TestCase::searchIndexPath('2'));
});

it("writes the local search index under this worker's directory", function (): void {
    // Resolve where a worker's own index would live, falling back to Statamic's shared default outside a parallel run
    $expected = TestCase::searchIndexPath($_SERVER['TEST_TOKEN'] ?? null) ?? storage_path('statamic/search');

    // Read the directory Statamic's local driver will create when an entry is saved
    $index = Search::index('default');
    Assert::assertInstanceOf(CombIndex::class, $index);
    $indexPath = $index->path();
    Assert::assertIsString($indexPath);

    // Expect the configured directory to be this worker's
    expect(str_replace('\\', '/', dirname($indexPath)))->toBe(str_replace('\\', '/', $expected));
});

it('names an add-on manifest per worker token', function (mixed $token, ?string $expected): void {
    // Expect the worker's own manifest path, or none without a usable token
    expect(TestCase::addonsCachePath($token))->toBe($expected);
})->with([
    'string token' => ['2', 'bootstrap/cache/test_2_addons.php'],
    'integer token' => [3, 'bootstrap/cache/test_3_addons.php'],
    'no token' => [null, null],
    'array token' => [['2'], null],
]);

it("boots Statamic on this worker's own add-on manifest", function (): void {
    // Boot again from a clean variable, as the first test in a worker does
    unset($_SERVER['STATAMIC_ADDONS_CACHE']);
    $this->refreshApplication();

    // Expect the worker's own file in a parallel run, and Statamic's usual one in a serial run
    $expected = TestCase::addonsCachePath($_SERVER['TEST_TOKEN'] ?? null) ?? 'bootstrap/cache/addons.php';
    expect(app(Manifest::class)->manifestPath)->toBe(app()->basePath($expected));
});
