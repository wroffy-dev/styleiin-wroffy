<?php

declare(strict_types=1);

use App\Services\Deskzo;

test('deskzo: the address is normalised to https and /api/v1/leads', function (): void {
    assert_same('https://crm.example.com', Deskzo::normaliseBase('  https://crm.example.com/  '));
    assert_same('https://crm.example.com', Deskzo::normaliseBase('https://crm.example.com/api/v1/leads'));
    assert_same('https://crm.example.com', Deskzo::normaliseBase('https://crm.example.com/api/v1/leads/'));
    assert_same('https://crm.example.com', Deskzo::normaliseBase('HTTPS://CRM.Example.com/API/V1/LEADS'));
    assert_same('https://crm.example.com:8443/deskzo', Deskzo::normaliseBase('https://crm.example.com:8443/deskzo/'));
    assert_same('https://crm.example.com/api/v1/leads', Deskzo::endpoint('https://crm.example.com'));
    assert_same('http://localhost:3000', Deskzo::normaliseBase('http://localhost:3000'));
    assert_same('http://127.0.0.1', Deskzo::normaliseBase('http://127.0.0.1/api/v1/leads'));
});

test('deskzo: unsafe addresses are refused', function (): void {
    foreach ([
        '' => 'Enter your Deskzo address',
        'http://crm.example.com' => 'https',
        'https://user:pass@crm.example.com' => 'username or password',
        'https://user@crm.example.com' => 'username or password',
        'ftp://crm.example.com' => 'https',
        'javascript:alert(1)' => '',
        'crm.example.com' => 'https://',
        'https://crm.example.com/?x=1' => '? or #',
        'https://crm.example.com/"><script>' => 'valid',
        'http://localhost.evil.com' => 'https',
    ] as $url => $expect) {
        $e = assert_throws(InvalidArgumentException::class, fn () => Deskzo::normaliseBase($url));
        if ($expect !== '') {
            assert_contains($expect, $e->getMessage(), "for $url");
        }
    }
});

test('deskzo: payload maps core fields, drops empty keys and never sends null', function (): void {
    $lead = ['id' => 42, 'name' => '', 'email' => 'ann@example.com', 'phone' => '+91 98765 43210', 'company' => 'Acme', 'job_title' => 'CTO',
        'message' => 'Need 20 licences', 'landing_url' => 'https://site.test/google-workspace?utm_source=google&utm_medium=cpc&utm_campaign=gw',
        'utm_source' => null, 'utm_medium' => '', 'utm_campaign' => null];
    $p = Deskzo::payload($lead, [], 'Business Standard', 'Contact', 'India');
    assert_same('ann@example.com', $p['name'], 'name falls back to email');
    assert_same('CTO', $p['designation']);
    assert_same('Business Standard', $p['product_interest']);
    assert_same('India', $p['country']);
    assert_same('website', $p['source']);
    assert_same('wroffy-lead-42', $p['external_id']);
    assert_same('google', $p['utm_source'], 'UTM read from the landing URL');
    assert_same('cpc', $p['utm_medium']);
    assert_same('gw', $p['utm_campaign']);
    assert_same('https://site.test/google-workspace?utm_source=google&utm_medium=cpc&utm_campaign=gw', $p['page_url']);
    foreach ($p as $k => $v) {
        assert_true($v !== null && $v !== '', "$k must not be empty");
    }
    assert_false(isset($p['city']) || isset($p['quantity']) || isset($p['budget']), 'empty keys are left out');
});

test('deskzo: stored UTMs win over the landing URL; lengths are capped', function (): void {
    $lead = ['id' => 1, 'name' => str_repeat('A', 300), 'email' => 'a@b.co', 'utm_source' => 'newsletter', 'landing_url' => 'https://x.test/?utm_source=google'];
    $p = Deskzo::payload($lead);
    assert_same('newsletter', $p['utm_source']);
    assert_same(200, mb_strlen($p['name']));
});

test('deskzo: form fields are mapped by alias, the rest appended to the message', function (): void {
    $lead = ['id' => 7, 'name' => 'Ravi', 'email' => 'ravi@example.com',
        // As LeadCapture stores it: the form's message, then the extra fields.
        'message' => "Please call me\n\nTown: Pune\nNo. of users: 25\nPreferred plan: Plus\nBudget: 1 lakh"];
    $fields = [
        ['name' => 'name', 'label' => 'Name', 'type' => 'NAME', 'value' => 'Ravi'],
        ['name' => 'email', 'label' => 'Email', 'type' => 'EMAIL', 'value' => 'ravi@example.com'],
        ['name' => 'message', 'label' => 'Message', 'type' => 'TEXTAREA', 'value' => 'Please call me'],
        ['name' => 'Town', 'label' => 'Town', 'type' => 'TEXT', 'value' => 'Pune'],
        ['name' => 'Region', 'label' => 'State', 'type' => 'TEXT', 'value' => 'Maharashtra'],
        ['name' => 'postal_code', 'label' => 'Postal code', 'type' => 'TEXT', 'value' => '411001'],
        ['name' => 'no_of_users', 'label' => 'No. of users', 'type' => 'NUMBER', 'value' => '25'],
        ['name' => 'budget', 'label' => 'Budget', 'type' => 'TEXT', 'value' => '1 lakh'],
        ['name' => 'preferred_plan', 'label' => 'Preferred plan', 'type' => 'SELECT', 'value' => 'Plus'],
        ['name' => 'apps', 'label' => 'Apps', 'type' => 'MULTISELECT', 'value' => ['Gmail', 'Drive']],
        ['name' => 'newsletter', 'label' => 'Newsletter', 'type' => 'CHECKBOX', 'value' => true],
        ['name' => 'consent', 'label' => 'I agree', 'type' => 'CONSENT', 'value' => 'Yes'],
        ['name' => '_internal', 'label' => 'Internal', 'type' => 'HIDDEN', 'value' => 'x'],
        ['name' => 'captcha', 'label' => 'Captcha', 'type' => 'TEXT', 'value' => '7'],
        ['name' => 'empty', 'label' => 'Empty', 'type' => 'TEXT', 'value' => ''],
    ];
    $p = Deskzo::payload($lead, $fields, null, 'Site design: Google Workspace enquiry');
    assert_same('Pune', $p['city']);
    assert_same('Maharashtra', $p['state']);
    assert_same('411001', $p['pincode']);
    assert_same(25, $p['quantity']);
    assert_same('1 lakh', $p['budget']);
    assert_same('Google Workspace enquiry', $p['product_interest'], '"Site design: " prefix removed');
    assert_same("Please call me\n\nPreferred plan: Plus\nApps: Gmail, Drive\nNewsletter: Yes", $p['message']);
});

test('deskzo: a quantity that is not a number goes into the message', function (): void {
    $p = Deskzo::payload(['id' => 3, 'email' => 'a@b.co', 'message' => 'Hi'], [
        ['name' => 'seats', 'label' => 'Seats', 'value' => 'about fifty'],
    ]);
    assert_false(isset($p['quantity']));
    assert_same("Hi\nQuantity: about fifty", $p['message']);
    assert_same(1000, Deskzo::quantity('1,000'));
    assert_same(7, Deskzo::quantity(' 7 '));
    assert_same(null, Deskzo::quantity('0'));
    assert_same(null, Deskzo::quantity('-3'));
    assert_same(null, Deskzo::quantity('2.5'));
});

test('deskzo: every response status is read correctly', function (): void {
    $r = Deskzo::interpret(201, ['reference' => 'DZ-1001']);
    assert_same(['sent', 'Lead created in Deskzo', 'DZ-1001'], [$r['outcome'], $r['message'], $r['reference']]);
    $r = Deskzo::interpret(200, ['lead' => ['reference' => 'DZ-7']]);
    assert_same(['sent', 'Already in Deskzo (duplicate)', 'DZ-7'], [$r['outcome'], $r['message'], $r['reference']]);
    $r = Deskzo::interpret(201, ['lead' => ['id' => 99]]);
    assert_same('99', $r['reference']);
    $r = Deskzo::interpret(202, ['routed_to' => 'Support inbox']);
    assert_same(['sent', 'Accepted by Deskzo without a new lead, routed to Support inbox'], [$r['outcome'], $r['message']]);
    assert_same('Accepted by Deskzo without a new lead', Deskzo::interpret(202, null)['message']);

    $r = Deskzo::interpret(429, null, '30');
    assert_same(['retry', 30], [$r['outcome'], $r['retry_after']]);
    assert_same(300, Deskzo::interpret(429, null, '9999')['retry_after'], 'Retry-After capped at 5 minutes');
    assert_same(null, Deskzo::interpret(503, null)['retry_after']);
    assert_same('retry', Deskzo::interpret(500, ['error' => 'boom'])['outcome']);
    assert_same('retry', Deskzo::interpret(599, null)['outcome']);

    $r = Deskzo::interpret(400, ['error' => 'Invalid lead', 'fields' => ['email' => 'is not valid', 'phone' => ['too long']]]);
    assert_same(['rejected', 'Invalid lead — email: is not valid; phone: too long'], [$r['outcome'], $r['message']]);
    assert_same(null, $r['reference']);
    assert_same('Deskzo refused the Key ID or Secret. Check Settings → Deskzo CRM.', Deskzo::interpret(401, null)['message']);
    assert_same('rejected', Deskzo::interpret(403, null)['outcome']);
    assert_same('The lead was too large for Deskzo (over 64 KB).', Deskzo::interpret(413, null)['message']);
    $r = Deskzo::interpret(404, null);
    assert_same(['rejected', 'Deskzo answered with status 404.'], [$r['outcome'], $r['message']]);
    assert_same('rejected', Deskzo::interpret(302, null)['outcome'], 'redirects are not followed');
    assert_same(null, Deskzo::interpret(201, ['lead' => 'oops'])['reference'], 'odd bodies do not break');
});

test('deskzo: Retry-After accepts seconds or an HTTP date', function (): void {
    assert_same(null, Deskzo::retryAfter(null));
    assert_same(null, Deskzo::retryAfter('soon'));
    assert_same(45, Deskzo::retryAfter('45'));
    $in = Deskzo::retryAfter(gmdate('D, d M Y H:i:s', time() + 120) . ' GMT');
    assert_true($in >= 118 && $in <= 120, "got $in");
    assert_same(0, Deskzo::retryAfter(gmdate('D, d M Y H:i:s', time() - 100) . ' GMT'));
});

test('deskzo: test connection sends Basic auth to the endpoint and reads the key name', function (): void {
    $seen = [];
    Deskzo::$transport = function (string $method, string $url, array $headers, ?string $body) use (&$seen): array {
        $seen = compact('method', 'url', 'headers', 'body');
        return ['status' => 200, 'body' => '{"ok":true,"key":{"name":"Website"}}', 'headers' => []];
    };
    try {
        $r = Deskzo::test('https://crm.example.com/api/v1/leads/', 'lck_123', 's3cret');
        assert_same(['ok' => true, 'message' => 'Connected to Deskzo (key "Website").'], $r);
        assert_same('GET', $seen['method']);
        assert_same('https://crm.example.com/api/v1/leads', $seen['url']);
        assert_same('Basic ' . base64_encode('lck_123:s3cret'), $seen['headers']['Authorization']);
        assert_same('application/json', $seen['headers']['Accept']);
        assert_same('application/json', $seen['headers']['Content-Type']);
        assert_same(null, $seen['body']);

        Deskzo::$transport = fn () => ['status' => 401, 'body' => '{"error":"bad key"}', 'headers' => []];
        assert_same(['ok' => false, 'message' => 'Deskzo refused the Key ID or Secret.'], Deskzo::test('https://crm.example.com', 'k', 's'));
        Deskzo::$transport = fn () => throw new RuntimeException('Could not reach Deskzo: timed out');
        assert_same(['ok' => false, 'message' => 'Could not reach Deskzo: timed out'], Deskzo::test('https://crm.example.com', 'k', 's'));
        assert_false(Deskzo::test('http://crm.example.com', 'k', 's')['ok'], 'http is refused before any request');
        assert_same(['ok' => false, 'message' => 'Enter the Key ID and the Secret.'], Deskzo::test('https://crm.example.com', 'k', ''));
    } finally {
        Deskzo::$transport = null;
    }
});
