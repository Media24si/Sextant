<?php

use App\Advisories\InvalidVersionRange;
use App\Advisories\VersionRange;
use App\Enums\Software;
use App\Models\Advisory;
use App\Versions\PreciseVersion;

/*
 * Exact version comparison and the ranges advisories are written in (SPEC
 * §11.10), with Livewire's GHSA-g3hc-697w-wm82 and GHSA-cj62-77f8-5j8p.
 */
it('orders versions exactly', function (string $a, string $b, ?int $order) {
    expect(PreciseVersion::compare($a, $b))->toBe($order)
        ->and(PreciseVersion::compare($b, $a))->toBe($order === null ? null : -$order);
})->with([
    'tag prefix' => ['v4.3.3', '4.3.3', 0],
    'missing parts are zeros' => ['13.39', '13.39.0', 0],
    'numbers, not text' => ['4.4.9', '4.4.14', -1],
    'pre-release before its release' => ['4.0.0-beta.1', '4.0.0', -1],
    'pre-release after the one before' => ['4.0.0-beta.1', '3.9.9', 1],
    'pre-releases in order' => ['4.0.0-beta.2', '4.0.0-beta.10', -1],
    'alpha, beta, RC' => ['4.0.0-beta.1', '4.0.0-RC1', -1],
    'Composer spelling' => ['4.0.0-beta1', '4.0.0-beta.1', 0],
    'without a dash' => ['4.0.0beta1', '4.0.0-beta.1', 0],
    'npm canary' => ['1.0.0-canary.3', '1.0.0-canary.20', -1],
    'numbers before words' => ['1.0.0-0', '1.0.0-alpha', -1],
    'dev before alpha' => ['1.0.0-dev', '1.0.0-alpha', -1],
    'Composer patch after its release' => ['1.0.0-p1', '1.0.0', 1],
    'build metadata' => ['1.0.0+build.5', '1.0.0', 0],
    'a branch' => ['dev-main', '4.3.3', null],
    'a branch alias' => ['4.x-dev', '4.3.3', null],
]);

it('says which ranges a version is in', function (string $version, bool $xss, bool $rce) {
    $compare = Advisory::comparison(null);
    $in = fn (array $ranges): bool => array_any($ranges, fn (string $range): bool => VersionRange::parse($range, $compare)->contains($version));

    expect($in(['>= 3.0.0-beta.1, <= 3.8.2', '>= 4.0.0-beta.1, <= 4.3.3']))->toBe($xss)
        ->and($in(['>= 4.3.2, < 4.4.14']))->toBe($rce);
})->with([
    ['2.12.6', false, false],
    ['3.0.0-alpha.1', false, false],
    ['3.0.0-beta.1', true, false],
    ['v3.8.2', true, false],
    ['v3.8.3', false, false],
    ['v4.0.0-beta.3', true, false],
    ['v4.3.1', true, false],
    ['v4.3.2', true, true],
    ['v4.3.3', true, true],
    ['v4.3.4', false, true],
    ['v4.4.13', false, true],
    ['v4.4.14', false, false],
    ['v5.0.0', false, false],
    ['dev-main', false, false],
]);

it('compares server software by its upstream version', function (Software $software, string $range, string $version, bool $in) {
    expect(VersionRange::parse($range, Advisory::comparison($software))->contains($version))->toBe($in);
})->with([
    'nginx' => [Software::Nginx, '>= 1.3.0, <= 1.29.4', '1.26.2', true],
    'nginx fixed' => [Software::Nginx, '>= 1.3.0, <= 1.29.4', '1.30.1', false],
    'distribution package' => [Software::Mysql, '< 8.0.41', '8.0.40-0ubuntu0.24.04.1', true],
    'kernel' => [Software::Kernel, '< 6.8.0-51', '6.8.0-49-generic', true],
    'kernel fixed' => [Software::Kernel, '< 6.8.0-51', '6.8.0-51-generic', false],
]);

it('writes every range the same way', function (string $typed, string $written) {
    expect((string) VersionRange::parse($typed, Advisory::comparison(null)))->toBe($written);
})->with([
    ['>=4.3.2,<4.4.14', '>= 4.3.2, < 4.4.14'],
    ['>= 4.3.2 < 4.4.14', '>= 4.3.2, < 4.4.14'],
    ['< v4.4.14, >= v4.3.2', '>= 4.3.2, < 4.4.14'],
    ['≥ 4.3.2, ≤ 4.4.13', '>= 4.3.2, <= 4.4.13'],
    ['= 1.2.3', '= 1.2.3'],
    [' <= 3.8.2 ', '<= 3.8.2'],
]);

it('refuses ranges it can\'t judge', function (string $range, string $message) {
    expect(fn () => VersionRange::parse($range, Advisory::comparison(null)))->toThrow(InvalidVersionRange::class, $message);
})->with([
    'the > lost when pasting' => ['= 4.3.2, < 4.4.14', '= 4.3.2 is only that one version. Did you mean >= 4.3.2?'],
    'no operator' => ['4.3.2', 'Start each version with >=, >, <=, < or ='],
    'empty' => ['', 'Start each version with'],
    'caret' => ['^4.3', 'Start each version with'],
    'alternatives in one row' => ['>= 3.0, < 3.8.3 || >= 4.0, < 4.3.4', 'Start each version with'],
    'not a version' => ['< latest', 'latest is not a version.'],
    'a wildcard' => ['>= 4.x', '4.x is not a version.'],
    'two upper ends' => ['< 3.8.3, < 4.3.4', 'Give one range per row'],
    'upside down' => ['>= 4.4.14, < 4.3.2', 'No version is in this range'],
    'nothing between' => ['> 4.3.2, < 4.3.2', 'No version is in this range'],
]);
