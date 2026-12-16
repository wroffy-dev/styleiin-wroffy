<?php

declare(strict_types=1);

use App\Builder\Controls;
use App\Services\Manufacturing;
use App\Services\Modules;

test('joint-venture shares are summed exactly, in hundredths', function (): void {
    $ok = Manufacturing::shares([['name' => 'A', 'percent' => '33.33'], ['name' => 'B', 'percent' => '33.33'], ['name' => 'C', 'percent' => '33.34']], 'Agreement');
    assert_true($ok['ok']);
    assert_same(['33.33', '33.33', '33.34'], array_column($ok['rows'], 'percent'));

    $pct = Manufacturing::shares([['name' => 'A', 'percent' => '51%'], ['name' => 'B', 'percent' => '49.00']], 'Agreement');
    assert_true($pct['ok'], 'a % sign and trailing zeros are fine');
    assert_same(['51', '49'], array_column($pct['rows'], 'percent'));

    assert_false(Manufacturing::shares([['name' => 'A', 'percent' => '50'], ['name' => 'B', 'percent' => '49.99']], 'x')['ok'], '99.99 is not 100');
    assert_false(Manufacturing::shares([['name' => 'A', 'percent' => '100']], 'x')['ok'], 'one holder is not a joint venture');
    assert_false(Manufacturing::shares([['name' => 'A', 'percent' => '50.555'], ['name' => 'B', 'percent' => '49.445']], 'x')['ok'], 'at most two decimals');
    assert_false(Manufacturing::shares([['name' => '', 'percent' => '50'], ['name' => 'B', 'percent' => '50']], 'x')['ok'], 'every holder is named');
    assert_false(Manufacturing::shares([['name' => 'A', 'percent' => '-50'], ['name' => 'B', 'percent' => '150']], 'x')['ok']);
    assert_false(Manufacturing::shares([['name' => 'A', 'percent' => '50'], ['name' => 'B', 'percent' => '50']], ' ')['ok'], 'a source is required');
});

test('figures need a value, a label and a source', function (): void {
    $f = Manufacturing::figures([
        ['value' => '450', 'suffix' => '+', 'label' => 'People', 'source' => 'HR, 2025'],
        ['value' => '12', 'label' => 'Presses', 'source' => ''],
        ['value' => '', 'label' => '', 'source' => ''],
    ]);
    assert_same(1, count($f['shown']));
    assert_same('People', $f['shown'][0]['label']);
    assert_same(['Presses needs a source'], $f['held']);
});

test('areas are formatted with their unit, and unknown areas stay blank', function (): void {
    assert_same('12,500 sq ft', Manufacturing::area('12500.00', 'SQFT'));
    assert_same('2.50 acres', Manufacturing::area('2.5', 'ACRE'));
    assert_same('', Manufacturing::area(null, 'SQM'));
});

test('the records control keeps positive ids up to its limit', function (): void {
    $c = ['type' => 'records', 'key' => 'items', 'default' => [], 'source' => 'facilities', 'limit' => 2];
    assert_same([3, 1], Controls::clean($c, ['3', 'x', '-4', 1, 3, ['nested'], 9]));
    assert_same([5, 6], Controls::clean($c, '5,6,7'));
    assert_same([], Controls::defaultOf($c));
});

test('the manufacturing module owns its admin screens', function (): void {
    assert_same('manufacturing', Modules::forPath('/admin/manufacturing'));
    assert_same('manufacturing', Modules::forPath('/admin/manufacturing/facilities/3'));
});
