<?php

declare(strict_types=1);

namespace App\Http;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\Countries;
use App\Services\Modules;

/**
 * Base for every admin screen and action.
 *
 * The constructor is the authentication boundary: an anonymous request gets
 * the site's own 404 (never a redirect that would name the sign-in screen),
 * and a half-authenticated one is sent to the MFA step it still owes. Each
 * action then calls authorize() for its own permission.
 */
abstract class AdminController extends Controller
{
    /** @var array<string, mixed> */
    protected array $me;

    public function __construct(Request $request)
    {
        parent::__construct($request);
        $state = Auth::state();
        if ($state['status'] === Auth::MFA_SETUP) {
            throw new RedirectException('/auth/setup-2fa');
        }
        if ($state['status'] === Auth::MFA_PENDING) {
            throw new RedirectException('/auth/verify-2fa');
        }
        if ($state['status'] !== Auth::AUTHENTICATED) {
            throw HttpException::notFound();
        }
        // A module switched off in Website settings → Modules does not exist for anyone.
        if (Modules::blocks($request->path)) {
            throw HttpException::notFound();
        }
        $this->me = $state['user'];
        View::share('me', $this->me);
        $country = Countries::adminCurrent();
        View::share('adminCountry', $country);
        // What the screens are about, in words: the market when markets are on, otherwise
        // the website itself (the country name alone reads like a different company).
        $site = \App\Core\Sites::multi() ? \App\Core\Sites::get(\App\Core\Sites::current()) : null;
        View::share('adminScope', Modules::enabled('markets') && !empty($country['name'])
            ? 'the ' . $country['name'] . ' market'
            : ($site ? \App\Core\Sites::label($site) : (string) \App\Services\Settings::get('website', 'site_name', 'this website')));
    }

    protected function authorize(string $permission): void
    {
        if (!Auth::can($permission)) {
            throw HttpException::forbidden();
        }
    }

    /** @param list<string> $permissions */
    protected function authorizeAny(array $permissions): void
    {
        if (!Auth::canAny($permissions)) {
            throw HttpException::forbidden();
        }
    }

    /** @param array<string, mixed> $data */
    protected function screen(string $template, array $data = []): Response
    {
        return Response::html(View::render('admin/' . $template, $data, 'layouts/admin'));
    }

    /** The ids ticked in a list's bulk bar (at most 1000). @return list<int> */
    protected function bulkIds(): array
    {
        $ids = array_filter(array_map('intval', array_filter($this->request->arr('ids'), 'is_scalar')), static fn (int $i) => $i > 0);
        return array_slice(array_values(array_unique($ids)), 0, 1000);
    }

    /** Flash the outcome of a bulk action and go back to the list. */
    protected function bulkDone(string $fallback, int $done, string $noun, array $skipped = []): Response
    {
        $message = $done . ' ' . $noun . ' updated.';
        if ($skipped) {
            $message .= ' Skipped: ' . implode('; ', array_slice($skipped, 0, 5)) . (count($skipped) > 5 ? ' and ' . (count($skipped) - 5) . ' more' : '') . '.';
        }
        $this->flash($message, $skipped && !$done ? 'warning' : 'success');
        return $this->back($fallback);
    }

    protected function id(string $value): int
    {
        if (!ctype_digit($value)) {
            throw HttpException::notFound();
        }
        return (int) $value;
    }
}
