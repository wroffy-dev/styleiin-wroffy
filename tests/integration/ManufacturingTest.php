<?php

declare(strict_types=1);

use App\Core\DB;
use App\Services\Manufacturing;

$facility = static fn (array $extra = []): array => $extra + [
    'name' => 'Unit ' . bin2hex(random_bytes(3)), 'legal_entity' => 'Example Industries Private Limited', 'city' => 'Gurugram',
    'state' => 'Haryana', 'country' => 'India', 'built_up_area' => '12,500', 'area_unit' => 'SQFT', 'processes' => "Stamping\nWelding", 'status' => 'DRAFT',
];

test('manufacturing screens open for staff with permission and not for others', function (): void {
    sign_in_as('super-admin');
    assert_same(200, dispatch(fake_request('GET', '/admin/manufacturing'))->status);
    foreach (array_keys(Manufacturing::TYPES) as $type) {
        assert_same(200, dispatch(fake_request('GET', '/admin/manufacturing/' . $type))->status, $type . ' list');
        assert_same(200, dispatch(fake_request('GET', '/admin/manufacturing/' . $type . '/new'))->status, $type . ' form');
    }
    assert_same(404, dispatch(fake_request('GET', '/admin/manufacturing/unknown'))->status);
    assert_contains('href="/admin/manufacturing/facilities"', dispatch(fake_request('GET', '/admin'))->body);

    sign_in_as('sales');
    assert_same(403, dispatch(fake_request('GET', '/admin/manufacturing'))->status);
});

test('only a verified facility can be published, and editing facts sends it back', function () use ($facility): void {
    sign_in_as('content-marketing');
    $in = $facility(['status' => 'PUBLISHED']);
    dispatch(fake_request('POST', '/admin/manufacturing/facilities', $in));
    assert_same(0, (int) DB::value('SELECT COUNT(*) FROM manufacturing_units WHERE name = ?', [$in['name']]), 'an unverified facility cannot be published');

    $in['status'] = 'DRAFT';
    dispatch(fake_request('POST', '/admin/manufacturing/facilities', $in));
    $row = DB::first('SELECT * FROM manufacturing_units WHERE name = ?', [$in['name']]);
    assert_true($row !== null);
    assert_same('12500.00', (string) $row['built_up_area'], 'thousands separators are accepted');
    assert_same(['Stamping', 'Welding'], json_decode((string) $row['processes'], true));
    assert_same(0, (int) $row['verified']);

    dispatch(fake_request('POST', '/admin/manufacturing/facilities/' . $row['id'], $in + ['verified' => '1']));
    assert_same(0, (int) DB::value('SELECT verified FROM manufacturing_units WHERE id = ?', [$row['id']]), 'without the verify permission the flag cannot be set');

    $verifier = sign_in_as('admin');
    dispatch(fake_request('POST', '/admin/manufacturing/facilities/' . $row['id'], ['status' => 'PUBLISHED', 'verified' => '1'] + $in));
    $row = DB::first('SELECT * FROM manufacturing_units WHERE id = ?', [$row['id']]);
    assert_same('PUBLISHED', $row['status']);
    assert_same(1, (int) $row['verified']);
    assert_same((int) $verifier['id'], (int) $row['verified_by_id']);
    assert_same(1, count(Manufacturing::published('facilities', [(int) $row['id']])));

    // A non-verifier saving without changes keeps it verified and published.
    sign_in_as('content-marketing');
    dispatch(fake_request('POST', '/admin/manufacturing/facilities/' . $row['id'], ['status' => 'PUBLISHED'] + $in));
    assert_same('PUBLISHED', DB::value('SELECT status FROM manufacturing_units WHERE id = ?', [$row['id']]));

    // Changing a fact unverifies it and takes it off the site.
    dispatch(fake_request('POST', '/admin/manufacturing/facilities/' . $row['id'], ['status' => 'PUBLISHED', 'workforce' => '450'] + $in));
    $row = DB::first('SELECT * FROM manufacturing_units WHERE id = ?', [$row['id']]);
    assert_same(0, (int) $row['verified']);
    assert_same('DRAFT', $row['status']);
    assert_same([], Manufacturing::published('facilities', [(int) $row['id']]));
});

test('certifications need a holder, sane dates, and disappear once expired', function (): void {
    sign_in_as('admin');
    $name = 'ISO 9001 ' . bin2hex(random_bytes(3));
    dispatch(fake_request('POST', '/admin/manufacturing/certifications', ['name' => $name, 'status' => 'DRAFT']));
    assert_same(0, (int) DB::value('SELECT COUNT(*) FROM certifications WHERE name = ?', [$name]), 'the holder is required');

    dispatch(fake_request('POST', '/admin/manufacturing/certifications', ['name' => $name, 'holder_entity' => 'Example Industries Private Limited',
        'valid_from' => '2026-01-01', 'valid_until' => '2025-01-01', 'status' => 'DRAFT']));
    assert_same(0, (int) DB::value('SELECT COUNT(*) FROM certifications WHERE name = ?', [$name]), 'expiry before issue is refused');

    dispatch(fake_request('POST', '/admin/manufacturing/certifications', ['name' => $name, 'holder_entity' => 'Example Industries Private Limited',
        'valid_from' => '2020-01-01', 'valid_until' => '2099-12-31', 'status' => 'PUBLISHED', 'verified' => '1']));
    $id = (int) DB::value('SELECT id FROM certifications WHERE name = ?', [$name]);
    assert_true($id > 0);
    assert_same(1, count(Manufacturing::published('certifications', [$id])));

    DB::update('certifications', ['valid_until' => '2021-01-01'], ['id' => $id]);
    assert_same([], Manufacturing::published('certifications', [$id]), 'expired certificates are not shown');
});

test('capabilities filter by lifecycle; milestones validate the year; delete goes to the recycle bin', function (): void {
    sign_in_as('content-marketing');
    $name = 'Hot stamping ' . bin2hex(random_bytes(3));
    dispatch(fake_request('POST', '/admin/manufacturing/capabilities', ['name' => $name, 'lifecycle' => 'FUTURE', 'status' => 'PUBLISHED',
        'process_steps' => "Blanking | Sheets are cut\nHeating\n | no title is skipped"]));
    $cap = DB::first('SELECT * FROM capabilities WHERE name = ?', [$name]);
    assert_true($cap !== null, 'capabilities need no verification');
    // A MySQL JSON column hands keys back in its own order: compare each step by key.
    $steps = array_map(static function (array $step): array {
        ksort($step);
        return $step;
    }, (array) json_decode((string) $cap['process_steps'], true));
    assert_same([['text' => 'Sheets are cut', 'title' => 'Blanking'], ['text' => '', 'title' => 'Heating']], $steps);
    assert_same(1, count(Manufacturing::published('capabilities', [(int) $cap['id']], ['lifecycle' => 'FUTURE'])));
    assert_same(0, count(Manufacturing::published('capabilities', [(int) $cap['id']], ['lifecycle' => 'CURRENT'])));

    $title = 'Founded ' . bin2hex(random_bytes(3));
    dispatch(fake_request('POST', '/admin/manufacturing/milestones', ['title' => $title, 'year' => '85', 'status' => 'DRAFT']));
    assert_same(0, (int) DB::value('SELECT COUNT(*) FROM milestones WHERE title = ?', [$title]));
    dispatch(fake_request('POST', '/admin/manufacturing/milestones', ['title' => $title, 'year' => '1985', 'month' => '13', 'status' => 'DRAFT']));
    assert_same(0, (int) DB::value('SELECT COUNT(*) FROM milestones WHERE title = ?', [$title]));
    dispatch(fake_request('POST', '/admin/manufacturing/milestones', ['title' => $title, 'year' => '1985', 'status' => 'DRAFT']));
    assert_same(1, (int) DB::value('SELECT COUNT(*) FROM milestones WHERE title = ?', [$title]));

    assert_same(303, dispatch(fake_request('POST', '/admin/manufacturing/capabilities/' . $cap['id'] . '/delete'))->status);
    $gone = DB::first('SELECT * FROM capabilities WHERE id = ?', [$cap['id']]);
    assert_true($gone['deleted_at'] !== null);
    assert_same('DRAFT', $gone['status']);
    assert_same([], Manufacturing::published('capabilities', [(int) $cap['id']]));
    assert_contains(e($name), dispatch(fake_request('GET', '/admin/trash'))->body);
});

test('builder pickers label rows that would not show', function () use ($facility): void {
    sign_in_as('content-marketing');
    $in = $facility();
    dispatch(fake_request('POST', '/admin/manufacturing/facilities', $in));
    $id = (int) DB::value('SELECT id FROM manufacturing_units WHERE name = ?', [$in['name']]);
    assert_same($in['name'] . ' (draft, not verified)', Manufacturing::options('facilities')[$id]);
});
