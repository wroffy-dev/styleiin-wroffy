<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Core\Audit;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Migrator;
use App\Core\Response;
use App\Core\ValidationException;
use App\Http\AdminController;
use App\Services\Deskzo;
use App\Services\Settings;
use InvalidArgumentException;

/** Settings → Deskzo CRM: connection, delivery counts, resend; and "Send to Deskzo" on a lead. */
final class DeskzoController extends AdminController
{
    public function index(): Response
    {
        $this->authorize('settings.manage');
        $needsUpdate = in_array('0008_deskzo.sql', Migrator::pending(), true);
        return $this->screen('settings/deskzo', [
            'title' => 'Deskzo CRM',
            's' => Deskzo::settings(),
            'counts' => $needsUpdate ? ['SENT' => 0, 'FAILED' => 0, 'PENDING' => 0] : Deskzo::counts(),
            'needsUpdate' => $needsUpdate,
        ]);
    }

    public function save(): Response
    {
        $this->authorize('settings.manage');
        [$base, $keyId, $secret] = $this->typed();
        $enabled = $this->request->bool('is_enabled');
        $hasSecret = $secret !== '' || Settings::secret('deskzo', 'secret') !== '';

        $errors = [];
        if ($base !== '') {
            try {
                $base = Deskzo::normaliseBase($base);
            } catch (InvalidArgumentException $e) {
                $errors['base_url'] = $e->getMessage();
            }
        }
        if (mb_strlen($keyId) > 200 || preg_match('/[\s:]/', $keyId)) {
            $errors['key_id'] = 'The Key ID cannot contain spaces or a colon.';
        }
        if (mb_strlen($secret) > 500) {
            $errors['secret'] = 'That Secret is too long.';
        }
        if ($enabled && ($base === '' || $keyId === '' || !$hasSecret)) {
            throw new ValidationException(['is_enabled' => 'Fill in the address, Key ID and Secret before turning Deskzo on.'] + $errors, 'Fill in the address, Key ID and Secret before turning Deskzo on.');
        }
        if ($errors) {
            throw new ValidationException($errors);
        }

        $before = Settings::group('deskzo');
        $input = ['base_url' => $base, 'key_id' => $keyId, 'is_enabled' => $enabled ? '1' : ''];
        if ($secret !== '') {
            $input['secret'] = $secret;
        }
        $saved = Settings::save('deskzo', $input, true);
        Audit::record('updated', 'Settings', 'deskzo',
            'Deskzo CRM ' . ($enabled ? 'on' : 'off') . ($secret !== '' ? ', new Secret stored' : ''),
            self::loggable($before), self::loggable($saved));
        $this->flash('Deskzo settings saved.' . ($enabled ? ' New website leads are now sent to Deskzo.' : ''));
        return $this->redirect('/admin/settings/deskzo');
    }

    /** Test with what is typed in the form; a blank Secret falls back to the stored one. */
    public function test(): Response
    {
        $this->authorize('settings.manage');
        [$base, $keyId, $secret] = $this->typed();
        $result = Deskzo::test($base, $keyId, $secret !== '' ? $secret : Settings::secret('deskzo', 'secret'));
        Settings::save('deskzo', [
            'last_test_at' => date('Y-m-d H:i:s'),
            'last_test_ok' => $result['ok'] ? '1' : '',
            'last_test_message' => mb_substr($result['message'], 0, 300),
        ], true);
        $this->flash($result['message'], $result['ok'] ? 'success' : 'error');
        return $this->redirect('/admin/settings/deskzo');
    }

    public function resend(): Response
    {
        $this->authorize('settings.manage');
        if (!Deskzo::isEnabled()) {
            $this->flash('Deskzo is switched off. Turn it on first.', 'error');
            return $this->redirect('/admin/settings/deskzo');
        }
        @set_time_limit(120);
        $r = Deskzo::resendFailed(25);
        Audit::record('updated', 'Settings', 'deskzo', "Resent failed leads to Deskzo: {$r['sent']} sent, {$r['failed']} still failing");
        $total = $r['sent'] + $r['failed'];
        $this->flash($total === 0 ? 'There are no failed leads to resend.' : "{$r['sent']} sent, {$r['failed']} still failing.", $r['failed'] > 0 ? 'error' : 'success');
        return $this->redirect('/admin/settings/deskzo');
    }

    /** "Send to Deskzo" on a lead's page. */
    public function sendLead(string $id): Response
    {
        $this->authorize('leads.edit');
        $leadId = $this->id($id);
        if (!DB::value('SELECT id FROM leads WHERE id = ? AND deleted_at IS NULL', [$leadId])) {
            throw HttpException::notFound();
        }
        if (!Deskzo::isEnabled()) {
            $this->flash('Deskzo is off. Turn it on in Settings → Deskzo CRM.', 'error');
            return $this->redirect('/admin/leads/' . $leadId);
        }
        $r = Deskzo::sendNow($leadId);
        Audit::record('updated', 'Lead', $leadId, 'Sent to Deskzo by hand: ' . $r['message']);
        $this->flash($r['outcome'] === 'sent' ? $r['message'] . (!empty($r['reference']) ? ' (' . $r['reference'] . ').' : '.') : 'Could not send to Deskzo: ' . $r['message'], $r['outcome'] === 'sent' ? 'success' : 'error');
        return $this->redirect('/admin/leads/' . $leadId . '#deskzo');
    }

    /** @return array{0:string, 1:string, 2:string} address, Key ID, Secret (raw, not trimmed inside) */
    private function typed(): array
    {
        $secret = $this->request->input('secret', '');
        return [$this->request->str('base_url'), $this->request->str('key_id'), is_string($secret) ? trim($secret) : ''];
    }

    /** What the audit log may see: never the Secret. */
    private static function loggable(array $s): array
    {
        return [
            'is_enabled' => (bool) ($s['is_enabled'] ?? false),
            'base_url' => (string) ($s['base_url'] ?? ''),
            'key_id' => (string) ($s['key_id'] ?? ''),
        ];
    }
}
