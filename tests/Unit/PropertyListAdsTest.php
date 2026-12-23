<?php

use App\Support\PropertyListAds;

test('no ads are inserted when there are no properties', function () {
    expect(PropertyListAds::insertAfterIndexes(0))->toBe([]);
});

test('a short list gets a single ad after the first property', function (int $count) {
    expect(PropertyListAds::insertAfterIndexes($count))->toBe([0]);
})->with([1, 2, 3, 4, 5]);

test('ads follow the first property and then every fifth one after it', function () {
    expect(PropertyListAds::insertAfterIndexes(6))->toBe([0, 5])
        ->and(PropertyListAds::insertAfterIndexes(24))->toBe([0, 5, 10, 15, 20]);
});

test('pagination continues the cadence', function () {
    expect(PropertyListAds::insertAfterIndexes(2, from: 25))->toBe([1])
        ->and(PropertyListAds::insertAfterIndexes(24, from: 25))->toBe([1, 6, 11, 16, 21])
        ->and(PropertyListAds::insertAfterIndexes(3, from: 13))->toBe([]);
});

test('the number of ads on earlier pages is counted', function (int $from, int $expected) {
    expect(PropertyListAds::countBefore($from))->toBe($expected);
})->with([
    [1, 0],
    [2, 1],
    [6, 1],
    [7, 2],
    [25, 5],
    [49, 10],
]);
