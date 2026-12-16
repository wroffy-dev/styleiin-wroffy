<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Sanitizer;
use App\Core\ValidationException;

/**
 * Manufacturing content of a corporate website: facilities, capabilities,
 * technology partners, certifications and milestones (Admin → Manufacturing),
 * and the published, verified rows the Manufacturing builder widgets show.
 *
 * Accuracy rules, enforced here rather than left to the screens:
 *  - facilities, partners, certifications and milestones have a "verified"
 *    flag that only staff with manufacturing.verify may set;
 *  - an unverified row cannot be published;
 *  - when someone without manufacturing.verify changes the facts of a
 *    verified row, it goes back to unverified (and a published row back to
 *    draft) until a verifier checks it again;
 *  - the public site never shows unverified rows, drafts, archived or
 *    deleted rows, or certificates past their expiry date.
 *
 * Each type is described by a list of fields, used both for validation and
 * by the generic admin screens.
 */
final class Manufacturing
{
    /**
     * type => table, labels, the field holding the title, whether it needs
     * verification, admin list order and the public order.
     */
    public const TYPES = [
        'facilities' => ['table' => 'manufacturing_units', 'label' => 'Facilities', 'one' => 'facility', 'title' => 'name', 'verify' => true,
            'order' => 'sort_order, name', 'icon' => 'building', 'trash' => 'facility',
            'help' => 'Plants and units. Keep each unit\'s figures to that unit only, and name the company that operates it.'],
        'capabilities' => ['table' => 'capabilities', 'label' => 'Capabilities', 'one' => 'capability', 'title' => 'name', 'verify' => false,
            'order' => 'sort_order, name', 'icon' => 'settings', 'trash' => 'capability',
            'help' => 'Processes and services, with their step-by-step flow. Mark planned ones as Future.'],
        'partners' => ['table' => 'technology_partners', 'label' => 'Technology partners', 'one' => 'partner', 'title' => 'name', 'verify' => true,
            'order' => 'sort_order, name', 'icon' => 'link', 'trash' => 'partner',
            'help' => 'Technology and joint-venture partners. Use a logo only with permission.'],
        'certifications' => ['table' => 'certifications', 'label' => 'Certifications', 'one' => 'certification', 'title' => 'name', 'verify' => true,
            'order' => 'sort_order, name', 'icon' => 'award', 'trash' => 'certification',
            'help' => 'Only certificates you hold, for the entity that holds them. Expired certificates disappear from the site automatically.'],
        'milestones' => ['table' => 'milestones', 'label' => 'Milestones', 'one' => 'milestone', 'title' => 'title', 'verify' => true,
            'order' => 'year, month, sort_order', 'icon' => 'calendar', 'trash' => 'milestone',
            'help' => 'The company timeline. Check every year against company records before publishing.'],
    ];

    public const STATUSES = ['DRAFT' => 'Draft', 'PUBLISHED' => 'Published', 'ARCHIVED' => 'Archived'];
    public const LIFECYCLES = ['CURRENT' => 'Current', 'FUTURE' => 'Future / planned'];
    public const AREA_UNITS = ['SQFT' => 'sq ft', 'SQM' => 'sq m', 'ACRE' => 'acres'];

    /**
     * Fields of a type: key => [kind, label, options]. Kinds:
     * text, textarea, int, decimal, year, month, select, date, url, icon,
     * image (stored as a media id in <key>_id), list (one per line, JSON),
     * steps ("Title | text" per line, JSON).
     *
     * @return array<string, array{0:string, 1:string, 2?:array<string, mixed>}>
     */
    public static function fields(string $type): array
    {
        return match ($type) {
            'facilities' => [
                'name' => ['text', 'Name', ['required' => true, 'max' => 200, 'fact' => true, 'help' => 'e.g. Unit 1, Ghiloth']],
                'code' => ['text', 'Internal code', ['max' => 40]],
                'legal_entity' => ['text', 'Operated by (exact legal name)', ['max' => 200, 'fact' => true, 'help' => 'The company that runs this facility. Its figures belong to this company only.']],
                'summary' => ['textarea', 'Short description', ['max' => 1000]],
                'address' => ['textarea', 'Address', ['max' => 1000, 'fact' => true]],
                'city' => ['text', 'City', ['max' => 120, 'fact' => true]],
                'state' => ['text', 'State', ['max' => 120, 'fact' => true]],
                'pincode' => ['text', 'PIN code', ['max' => 20, 'fact' => true]],
                'country' => ['text', 'Country', ['max' => 120, 'fact' => true]],
                'site_area' => ['decimal', 'Site / land area', ['fact' => true, 'help' => 'Leave blank if not confirmed.']],
                'built_up_area' => ['decimal', 'Built-up area', ['fact' => true]],
                'area_unit' => ['select', 'Area unit', ['choices' => self::AREA_UNITS, 'fact' => true]],
                'workforce' => ['int', 'Workforce', ['min' => 0, 'max' => 1000000, 'fact' => true]],
                'processes' => ['list', 'Processes (one per line)', ['max' => 40, 'fact' => true]],
                'image' => ['image', 'Photo', ['help' => 'A real photograph of this facility.']],
                'map_url' => ['url', 'Map link', ['max' => 500]],
            ],
            'capabilities' => [
                'name' => ['text', 'Name', ['required' => true, 'max' => 200]],
                'summary' => ['textarea', 'Summary', ['max' => 1000]],
                'description' => ['textarea', 'Description', ['max' => 10000]],
                'icon' => ['icon', 'Icon'],
                'image' => ['image', 'Image'],
                'process_steps' => ['steps', 'Process steps', ['max' => 20, 'help' => 'One step per line: Title | what happens. For example: Laser cutting | Blanks are cut to size']],
                'lifecycle' => ['select', 'Lifecycle', ['choices' => self::LIFECYCLES, 'help' => 'Future capabilities are always labelled as planned on the site.']],
                'seo_title' => ['text', 'SEO title', ['max' => 255]],
                'seo_description' => ['textarea', 'SEO description', ['max' => 500]],
            ],
            'partners' => [
                'name' => ['text', 'Name', ['required' => true, 'max' => 200, 'fact' => true]],
                'country' => ['text', 'Country', ['max' => 120, 'fact' => true]],
                'process_area' => ['text', 'Area of collaboration', ['max' => 200, 'fact' => true]],
                'since_year' => ['year', 'Since (year)', ['fact' => true]],
                'description' => ['textarea', 'Description', ['max' => 2000, 'fact' => true]],
                'logo' => ['image', 'Logo', ['help' => 'Only with the partner\'s permission.']],
                'website_url' => ['url', 'Website', ['max' => 500]],
            ],
            'certifications' => [
                'name' => ['text', 'Name', ['required' => true, 'max' => 200, 'fact' => true, 'help' => 'e.g. IATF 16949:2016']],
                'standard' => ['text', 'Standard', ['max' => 120, 'fact' => true]],
                'holder_entity' => ['text', 'Held by (exact legal name)', ['required' => true, 'max' => 200, 'fact' => true, 'help' => 'The company named on the certificate.']],
                'issuing_body' => ['text', 'Issued by', ['max' => 200, 'fact' => true]],
                'certificate_no' => ['text', 'Certificate number', ['max' => 120, 'fact' => true]],
                'scope' => ['textarea', 'Scope', ['max' => 2000, 'fact' => true]],
                'valid_from' => ['date', 'Valid from', ['fact' => true]],
                'valid_until' => ['date', 'Valid until', ['fact' => true, 'help' => 'The certificate disappears from the site after this date.']],
                'image' => ['image', 'Certificate image or mark'],
                'document' => ['image', 'Certificate (PDF)', ['kind' => 'DOCUMENT']],
            ],
            'milestones' => [
                'year' => ['year', 'Year', ['required' => true, 'fact' => true]],
                'month' => ['month', 'Month (optional)', ['fact' => true]],
                'title' => ['text', 'Title', ['required' => true, 'max' => 200, 'fact' => true]],
                'description' => ['textarea', 'Description', ['max' => 2000, 'fact' => true]],
                'image' => ['image', 'Image'],
            ],
            default => throw new \InvalidArgumentException('Unknown manufacturing type.'),
        };
    }

    public static function exists(string $type): bool
    {
        return isset(self::TYPES[$type]);
    }

    /** @return array<string, mixed> */
    public static function meta(string $type): array
    {
        return self::TYPES[$type] ?? throw new \InvalidArgumentException('Unknown manufacturing type.');
    }

    // --- admin --------------------------------------------------------------------------

    /** Rows for the admin list (not deleted), with the image address. @return list<array<string, mixed>> */
    public static function adminList(string $type): array
    {
        $m = self::meta($type);
        $image = self::imageColumn($type);
        return DB::all(
            "SELECT t.*, md.url AS image_url FROM `{$m['table']}` t LEFT JOIN media md ON md.id = t.`$image`
              WHERE t.deleted_at IS NULL ORDER BY " . self::prefixed($m['order']) . ' LIMIT 1000'
        );
    }

    /** @return array<string, mixed>|null one row for the editor, with media addresses filled in */
    public static function find(string $type, int $id): ?array
    {
        $m = self::meta($type);
        $row = DB::first("SELECT * FROM `{$m['table']}` WHERE id = ? AND deleted_at IS NULL", [$id]);
        if (!$row) {
            return null;
        }
        foreach (self::fields($type) as $key => [$kind]) {
            if ($kind === 'image') {
                $mid = $row[self::mediaColumn($key)] ?? null;
                $row[$key] = $mid ? (string) DB::value('SELECT url FROM media WHERE id = ?', [$mid]) : '';
            } elseif (in_array($kind, ['list', 'steps'], true)) {
                $row[$key] = self::json($row[$key] ?? null);
            }
        }
        return $row;
    }

    /** Counts per type for the overview: total, published, waiting for verification. @return array<string, array{total:int, published:int, unverified:int}> */
    public static function counts(): array
    {
        $out = [];
        foreach (self::TYPES as $type => $m) {
            $row = DB::first(
                "SELECT COUNT(*) AS total, SUM(status = 'PUBLISHED') AS published" . ($m['verify'] ? ', SUM(verified = 0) AS unverified' : ', 0 AS unverified')
                . " FROM `{$m['table']}` WHERE deleted_at IS NULL"
            ) ?? [];
            $out[$type] = ['total' => (int) ($row['total'] ?? 0), 'published' => (int) ($row['published'] ?? 0), 'unverified' => (int) ($row['unverified'] ?? 0)];
        }
        return $out;
    }

    /**
     * Validate and store a row. $canVerify is whether the person saving holds
     * manufacturing.verify.
     *
     * @param array<string, mixed> $input form input
     * @param array<string, mixed>|null $current the row being edited (from find())
     * @return array{id:int, notes:list<string>, before:array<string,mixed>, after:array<string,mixed>}
     */
    public static function save(string $type, array $input, ?array $current, bool $canVerify): array
    {
        $m = self::meta($type);
        $fields = self::fields($type);
        $errors = [];
        $row = [];
        $notes = [];

        foreach ($fields as $key => $def) {
            [$kind, $label] = $def;
            $o = $def[2] ?? [];
            $raw = $input[$key] ?? null;
            try {
                $value = self::clean($kind, $raw, $o);
            } catch (\UnexpectedValueException $e) {
                $errors[$key] = $label . ' ' . $e->getMessage();
                continue;
            }
            if (!empty($o['required']) && ($value === null || $value === '' || $value === [])) {
                $errors[$key] = $label . ' is required.';
                continue;
            }
            if ($kind === 'image') {
                $row[self::mediaColumn($key)] = $value === '' ? null : self::mediaId((string) $value, $key, $label, $errors);
            } elseif (in_array($kind, ['list', 'steps'], true)) {
                $row[$key] = $value === [] ? null : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } else {
                $row[$key] = $value;
            }
        }

        $status = (string) ($input['status'] ?? 'DRAFT');
        if (!isset(self::STATUSES[$status])) {
            $errors['status'] = 'Choose a status.';
        }
        $sort = $input['sort_order'] ?? 0;
        $row['sort_order'] = is_numeric($sort) ? max(-100000, min(100000, (int) $sort)) : 0;

        if ($type === 'certifications' && !empty($row['valid_from']) && !empty($row['valid_until']) && $row['valid_until'] < $row['valid_from']) {
            $errors['valid_until'] = 'Valid until must be after valid from.';
        }
        if ($errors) {
            throw new ValidationException($errors);
        }

        if ($m['verify']) {
            $wasVerified = (bool) ($current['verified'] ?? false);
            $verified = $wasVerified;
            if ($canVerify) {
                $verified = !empty($input['verified']) && $input['verified'] !== '0';
            } elseif ($wasVerified && self::factsChanged($type, $current, $row)) {
                $verified = false;
                $notes[] = 'The facts changed, so this ' . $m['one'] . ' needs to be verified again before it can be published.';
            }
            if ($status === 'PUBLISHED' && !$verified) {
                if ($current !== null && ($current['status'] ?? '') === 'PUBLISHED' && $wasVerified) {
                    $status = 'DRAFT';
                    $notes[] = 'It was taken off the site until it is verified.';
                } else {
                    throw ValidationException::with('status', 'Only a verified ' . $m['one'] . ' can be published. Someone with permission to verify must check it first.');
                }
            }
            $row['verified'] = $verified ? 1 : 0;
            if ($verified && !$wasVerified) {
                $row['verified_at'] = now();
                $row['verified_by_id'] = self::actorId();
            } elseif (!$verified) {
                $row['verified_at'] = null;
                $row['verified_by_id'] = null;
            }
        }
        $row['status'] = $status;

        $title = (string) ($row[$m['title']] ?? '');
        $slugSource = $type === 'milestones' ? $row['year'] . ' ' . $title : $title;
        $row['slug'] = Slugs::unique($m['table'], Slugs::make($slugSource), $current ? (int) $current['id'] : null);

        if ($current) {
            DB::update($m['table'], $row, ['id' => $current['id']]);
            $id = (int) $current['id'];
        } else {
            $id = DB::insert($m['table'], $row);
        }
        $before = $current ? array_intersect_key($current, $row) : [];
        return ['id' => $id, 'notes' => $notes, 'before' => $before, 'after' => $row];
    }

    /** Move a row to the recycle bin (as a draft, freeing its address). */
    public static function trash(string $type, array $row): void
    {
        $m = self::meta($type);
        DB::update($m['table'], ['deleted_at' => now(), 'status' => 'DRAFT', 'slug' => Slugs::trashed((string) $row['slug'], (int) $row['id'])], ['id' => $row['id']]);
    }

    // --- public -------------------------------------------------------------------------

    /**
     * What the public site may show: published, verified (where required),
     * not deleted, certificates not expired. $ids picks and orders rows;
     * empty = all of them in their own order.
     *
     * @param list<int> $ids
     * @param array{lifecycle?:string, limit?:int} $opts
     * @return list<array<string, mixed>>
     */
    public static function published(string $type, array $ids = [], array $opts = []): array
    {
        $m = self::meta($type);
        $image = self::imageColumn($type);
        $sql = "SELECT t.*, md.url AS image_url, md.alt_text AS image_alt FROM `{$m['table']}` t LEFT JOIN media md ON md.id = t.`$image`
                 WHERE t.deleted_at IS NULL AND t.status = 'PUBLISHED'";
        $params = [];
        if ($m['verify']) {
            $sql .= ' AND t.verified = 1';
        }
        if ($type === 'certifications') {
            $sql .= ' AND (t.valid_until IS NULL OR t.valid_until >= CURDATE())';
        }
        if ($type === 'capabilities' && in_array($opts['lifecycle'] ?? '', ['CURRENT', 'FUTURE'], true)) {
            $sql .= ' AND t.lifecycle = ?';
            $params[] = $opts['lifecycle'];
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($i) => $i > 0)));
        if ($ids) {
            [$in, $p] = DB::in($ids);
            $sql .= " AND t.id IN ($in) ORDER BY FIELD(t.id, $in)";
            $params = array_merge($params, $p, $p);
        } else {
            $sql .= ' ORDER BY ' . self::prefixed($m['order']);
        }
        $limit = (int) ($opts['limit'] ?? 0);
        $sql .= ' LIMIT ' . ($limit > 0 ? min($limit, 200) : 200);
        $rows = DB::all($sql, $params);
        foreach ($rows as &$r) {
            foreach (self::fields($type) as $key => [$kind]) {
                if (in_array($kind, ['list', 'steps'], true)) {
                    $r[$key] = self::json($r[$key] ?? null);
                }
            }
            if ($type === 'certifications' && !empty($r['document_id'])) {
                $r['document_url'] = (string) DB::value('SELECT url FROM media WHERE id = ?', [$r['document_id']]);
            }
        }
        unset($r);
        return $rows;
    }

    /** id => label for the builder pickers, with the row's state when it would not show. @return array<int, string> */
    public static function options(string $type): array
    {
        $m = self::meta($type);
        $out = [];
        foreach (DB::all("SELECT * FROM `{$m['table']}` WHERE deleted_at IS NULL ORDER BY " . $m['order'] . ' LIMIT 500') as $r) {
            $label = $type === 'milestones' ? $r['year'] . ' — ' . $r['title'] : (string) $r[$m['title']];
            $flags = [];
            if ($r['status'] !== 'PUBLISHED') {
                $flags[] = strtolower((string) $r['status']);
            }
            if ($m['verify'] && !(int) $r['verified']) {
                $flags[] = 'not verified';
            }
            $out[(int) $r['id']] = $label . ($flags ? ' (' . implode(', ', $flags) . ')' : '');
        }
        return $out;
    }

    /** "12,500 sq ft" or '' when unknown. */
    public static function area(mixed $value, string $unit): string
    {
        if ($value === null || $value === '' || !is_numeric($value)) {
            return '';
        }
        $n = (float) $value;
        return number_format($n, fmod($n, 1.0) === 0.0 ? 0 : 2) . ' ' . (self::AREA_UNITS[$unit] ?? '');
    }

    // --- widget helpers -------------------------------------------------------------------

    /** Heading + introduction of a Manufacturing widget, or ''. @param array<string, mixed> $s */
    public static function head(array $s): string
    {
        $heading = trim((string) ($s['heading'] ?? ''));
        $intro = trim((string) ($s['intro'] ?? ''));
        if ($heading === '' && $intro === '') {
            return '';
        }
        return '<header class="mfg-head">' . ($heading !== '' ? '<h2>' . e($heading) . '</h2>' : '')
            . ($intro !== '' ? '<p>' . nl2br(e($intro)) . '</p>' : '') . '</header>';
    }

    /**
     * Joint-venture shareholders, checked before they are shown: every row
     * named, every share a number up to two decimals, a source given, and the
     * shares adding up to exactly 100 (summed in hundredths, so no rounding).
     *
     * @param list<array<string, mixed>> $holders
     * @return array{ok:bool, problems:list<string>, rows:list<array{name:string, country:string, percent:string, hundredths:int}>}
     */
    public static function shares(array $holders, string $source): array
    {
        $rows = [];
        $problems = [];
        $total = 0;
        foreach ($holders as $i => $h) {
            $name = trim((string) ($h['name'] ?? ''));
            $pct = trim(str_replace('%', '', (string) ($h['percent'] ?? '')));
            if ($name === '' && $pct === '') {
                continue;
            }
            if ($name === '') {
                $problems[] = 'Shareholder ' . ($i + 1) . ' has no name.';
            }
            if (!preg_match('/^(\d{1,3})(?:\.(\d{1,2}))?$/', $pct, $m) || (int) $m[1] > 100) {
                $problems[] = ($name ?: 'Shareholder ' . ($i + 1)) . ': the share must be a number from 0 to 100.';
                continue;
            }
            $hundredths = (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
            $total += $hundredths;
            $rows[] = ['name' => $name, 'country' => trim((string) ($h['country'] ?? '')), 'percent' => rtrim(rtrim(sprintf('%d.%02d', intdiv($hundredths, 100), $hundredths % 100), '0'), '.'), 'hundredths' => $hundredths];
        }
        if (count($rows) < 2) {
            $problems[] = 'Add at least two shareholders.';
        }
        if ($rows && $total !== 10000) {
            $problems[] = sprintf('The shares add up to %d.%02d%%, not 100%%.', intdiv($total, 100), $total % 100);
        }
        if (trim($source) === '') {
            $problems[] = 'Give the source of these figures.';
        }
        return ['ok' => $problems === [], 'problems' => $problems, 'rows' => $rows];
    }

    /**
     * Figures that may be shown: a value, what it measures and its source.
     * @param list<array<string, mixed>> $stats
     * @return array{shown:list<array<string, string>>, held:list<string>}
     */
    public static function figures(array $stats): array
    {
        $shown = [];
        $held = [];
        foreach ($stats as $i => $st) {
            $row = array_map(static fn ($v) => trim(is_scalar($v) ? (string) $v : ''), $st + ['value' => '', 'suffix' => '', 'label' => '', 'source' => '']);
            if ($row['value'] === '' && $row['label'] === '') {
                continue;
            }
            if ($row['value'] === '' || $row['label'] === '' || $row['source'] === '') {
                $held[] = ($row['label'] ?: 'Figure ' . ($i + 1)) . ' needs ' . ($row['source'] === '' ? 'a source' : 'a value and a label');
                continue;
            }
            $shown[] = $row;
        }
        return ['shown' => $shown, 'held' => $held];
    }

    // --- helpers ------------------------------------------------------------------------

    /** @param array<string, mixed> $o */
    private static function clean(string $kind, mixed $raw, array $o): mixed
    {
        $str = is_scalar($raw) ? trim((string) $raw) : '';
        $max = (int) ($o['max'] ?? 0);
        switch ($kind) {
            case 'text':
                return Sanitizer::line($str, $max ?: 255) ?: null;
            case 'textarea':
                return Sanitizer::text($str, $max ?: 5000) ?: null;
            case 'int':
                if ($str === '') {
                    return null;
                }
                if (!preg_match('/^\d+$/', $str) || (int) $str < ($o['min'] ?? 0) || (int) $str > ($o['max'] ?? PHP_INT_MAX)) {
                    throw new \UnexpectedValueException('must be a whole number.');
                }
                return (int) $str;
            case 'decimal':
                $str = str_replace([',', ' '], '', $str);
                if ($str === '') {
                    return null;
                }
                if (!preg_match('/^\d{1,12}(\.\d{1,2})?$/', $str)) {
                    throw new \UnexpectedValueException('must be a number like 12500 or 12500.50.');
                }
                return $str;
            case 'year':
                if ($str === '') {
                    return null;
                }
                if (!preg_match('/^\d{4}$/', $str) || (int) $str < 1900 || (int) $str > 2100) {
                    throw new \UnexpectedValueException('must be a four-digit year.');
                }
                return (int) $str;
            case 'month':
                if ($str === '') {
                    return null;
                }
                if (!preg_match('/^\d{1,2}$/', $str) || (int) $str < 1 || (int) $str > 12) {
                    throw new \UnexpectedValueException('must be 1 to 12.');
                }
                return (int) $str;
            case 'select':
                $choices = $o['choices'] ?? [];
                if ($str === '') {
                    return (string) array_key_first($choices);
                }
                if (!array_key_exists($str, $choices)) {
                    throw new \UnexpectedValueException('has an invalid value.');
                }
                return $str;
            case 'date':
                if ($str === '') {
                    return null;
                }
                $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $str);
                if (!$d || $d->format('Y-m-d') !== $str) {
                    throw new \UnexpectedValueException('must be a date (YYYY-MM-DD).');
                }
                return $str;
            case 'url':
                if ($str === '') {
                    return null;
                }
                $url = Sanitizer::url($str);
                if ($url === '' || mb_strlen($url) > ($max ?: 500)) {
                    throw new \UnexpectedValueException('must be a web address (https://…).');
                }
                return $url;
            case 'icon':
                return in_array($str, \App\Cms\Icons::names(), true) ? $str : null;
            case 'image':
                return $str === '' ? '' : Sanitizer::url($str, true);
            case 'list':
                $lines = is_array($raw) ? $raw : (preg_split('/\R/', $str) ?: []);
                $out = [];
                foreach ($lines as $line) {
                    $line = Sanitizer::line(is_scalar($line) ? (string) $line : '', 200);
                    if ($line !== '') {
                        $out[] = $line;
                    }
                }
                return array_slice($out, 0, $max ?: 40);
            case 'steps':
                $lines = is_array($raw) ? $raw : (preg_split('/\R/', $str) ?: []);
                $out = [];
                foreach ($lines as $line) {
                    if (is_array($line)) {
                        $title = Sanitizer::line((string) ($line['title'] ?? ''), 160);
                        $text = Sanitizer::line((string) ($line['text'] ?? ''), 600);
                    } else {
                        [$title, $text] = array_pad(array_map('trim', explode('|', (string) $line, 2)), 2, '');
                        $title = Sanitizer::line($title, 160);
                        $text = Sanitizer::line($text, 600);
                    }
                    if ($title !== '') {
                        $out[] = ['title' => $title, 'text' => $text];
                    }
                }
                return array_slice($out, 0, $max ?: 20);
        }
        return null;
    }

    /** @param array<string, string> $errors */
    private static function mediaId(string $url, string $key, string $label, array &$errors): ?int
    {
        $id = DB::value('SELECT id FROM media WHERE url = ? AND deleted_at IS NULL', [$url]);
        if (!$id) {
            $errors[$key] = $label . ': choose a file from the media library.';
            return null;
        }
        return (int) $id;
    }

    /** @param array<string, mixed>|null $current @param array<string, mixed> $row */
    private static function factsChanged(string $type, ?array $current, array $row): bool
    {
        if ($current === null) {
            return false;
        }
        foreach (self::fields($type) as $key => $def) {
            if (empty($def[2]['fact'])) {
                continue;
            }
            $old = $current[$key] ?? null;
            if (is_array($old)) {
                $old = $old === [] ? null : json_encode($old, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $new = $row[$key] ?? null;
            if ((string) ($old ?? '') !== (string) ($new ?? '')) {
                // Numbers come back from MySQL as strings with decimals: compare as numbers.
                if (is_numeric($old) && is_numeric($new) && (float) $old === (float) $new) {
                    continue;
                }
                return true;
            }
        }
        return false;
    }

    private static function mediaColumn(string $key): string
    {
        return $key . '_id';
    }

    private static function imageColumn(string $type): string
    {
        return $type === 'partners' ? 'logo_id' : 'image_id';
    }

    private static function prefixed(string $order): string
    {
        return implode(', ', array_map(static fn ($c) => 't.' . trim($c), explode(',', $order)));
    }

    /** @return list<mixed> */
    private static function json(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        $d = is_string($value) ? json_decode($value, true) : null;
        return is_array($d) ? array_values($d) : [];
    }

    private static function actorId(): ?int
    {
        $user = \App\Core\Auth::user();
        return $user ? (int) $user['id'] : null;
    }
}
