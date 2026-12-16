<?php

declare(strict_types=1);

namespace App\Core;

use App\Http\Controllers\InstallController;
use App\Http\Controllers\Site\ErrorController;
use App\Services\Attribution;
use App\Services\Settings;
use Throwable;

/**
 * The request pipeline:
 *
 *   installer (until installed) → canonical host → session (admin/auth only)
 *     → CSRF → route → controller → error mapping → security headers
 *     → attribution cookies
 */
final class Kernel
{
    public function __construct(private Router $router)
    {
    }

    public static function surface(Request $request): string
    {
        $path = $request->path;
        $media = (string) config('app.media_path', '/media');
        if ($path === $media || str_starts_with($path, $media . '/')) {
            return 'media';
        }
        if (!Installation::installed()) {
            return 'admin';
        }
        if ($path === '/admin' || str_starts_with($path, '/admin/')
            || $path === config('app.login_path') || str_starts_with($path, '/auth/')
            || str_starts_with($path, '/preview/')) {
            return 'admin';
        }
        return 'site';
    }

    public function handle(Request $request): Response
    {
        Audit::setRequest($request);
        \App\Cms\Ui::resetPage();
        $surface = self::surface($request);
        $staffMedia = false;

        try {
            if (!Installation::installed()) {
                $response = $this->installer($request);
                Security::apply($response, $request, $surface);
                return $response;
            }

            // Which website: decided by the domain, before anything touches a database.
            $site = Sites::forHost($request->host());
            if ($site === null) {
                if (!in_array($request->path, ['/health', '/ready'], true)) {
                    $response = new Response('Not found.', 404, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']);
                    Security::apply($response, $request, 'site');
                    return $response;
                }
                $site = Sites::primary();
            }
            Sites::activate($site);
            if ($surface === 'admin' && $site !== Sites::primary()) {
                // The admin, sign-in and previews answer on the primary site's domains only.
                $surface = 'site';
                throw HttpException::notFound();
            }

            Request::trustProxies((string) Settings::get('website', 'trusted_proxies', ''));

            $canonical = $this->canonicalRedirect($request);
            if ($canonical !== null) {
                return Response::redirect($canonical, 308);
            }

            if ($surface === 'admin') {
                Session::start($request);
                if ($request->bodyTooLarge()) {
                    // PHP dropped the whole body, token included: say why rather than "session expired".
                    throw new HttpException(413, 'The file is larger than the server allows (' . upload_limit()
                        . '). Raise upload_max_filesize and post_max_size in the hosting panel.');
                }
                if ($request->isPost() && !Csrf::verify($request)) {
                    throw new HttpException(419, 'Your session expired. Please reload the page and try again.');
                }
                $this->enterAdminSite($request);
            } elseif ($surface === 'media' && Sites::multi() && Sites::isPrimary()
                && $request->cookie((string) config('app.session.name')) !== null) {
                $staffMedia = $this->enterStaffMediaSite($request);
            }

            $response = $this->router->dispatch($request);
            if ($surface === 'admin') {
                $this->afterIdentityChange($request, $response);
            }
        } catch (\App\Http\RedirectException $e) {
            $response = Response::redirect($e->to, 303);
        } catch (ValidationException $e) {
            $response = $this->validationResponse($request, $e);
        } catch (HttpException $e) {
            $response = $this->httpErrorResponse($request, $e, $surface);
        } catch (Throwable $e) {
            ErrorHandler::report($e);
            if (config('app.debug')) {
                throw $e;
            }
            $response = $this->httpErrorResponse($request, new HttpException(500), $surface);
        }

        Security::apply($response, $request, $surface);
        if ($staffMedia) {
            // Another site's file at the primary site's address: for this signed-in browser only.
            $response->header('Cache-Control', 'private, no-cache');
        }
        if ($surface === 'site') {
            self::brand($response);
        }
        if ($surface === 'site' && $request->method === 'GET' && $response->status === 200) {
            Attribution::capture($request, $response);
        }
        return $response;
    }

    /** "{brand}" in anything a visitor sees becomes the brand name from settings. */
    public static function brand(Response $response): void
    {
        if (!str_contains($response->body, \App\Services\Brand::TOKEN)) {
            return;
        }
        $type = (string) ($response->headers['Content-Type'] ?? '');
        if (str_contains($type, 'json')) {
            $name = substr((string) json_encode(\App\Services\Brand::name(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG), 1, -1);
            $response->body = str_replace(\App\Services\Brand::TOKEN, $name, $response->body);
        } elseif (str_contains($type, 'html') || str_contains($type, 'xml') || str_contains($type, 'text/plain')) {
            $response->body = \App\Services\Brand::html($response->body);
        }
    }

    /**
     * Sign-in was checked against the primary database. Everything except the
     * staff/profile/sites screens then works on the site picked in the switcher.
     */
    private function enterAdminSite(Request $request): void
    {
        if (!Sites::multi() || Sites::isIdentityPath($request->path)) {
            return;
        }
        $user = Auth::user();
        if ($user === null) {
            return; // AdminController answers 404 or sends the user to the MFA step.
        }
        $target = Sites::adminSite($user);
        if ($target === null) {
            throw HttpException::forbidden();
        }
        Sites::activate($target);
    }

    /**
     * The builder and previews show media as /media/… on the primary domain.
     * For a signed-in staff member working on another site, serve that site's file.
     */
    private function enterStaffMediaSite(Request $request): bool
    {
        Session::start($request);
        $user = Auth::user();
        $target = $user ? Sites::adminSite($user) : null;
        if ($target === null || $target === Sites::primary()) {
            return false;
        }
        Sites::activate($target);
        return true;
    }

    /** Staff, roles, profile, MFA and sites are edited in the primary database: copy them to the other sites. */
    private function afterIdentityChange(Request $request, Response $response): void
    {
        // Sign-in and the sites screen keep their own copies current; only staff and profile edits change who is who.
        $changes = $request->path === '/admin/staff' || str_starts_with($request->path, '/admin/staff/')
            || $request->path === '/admin/profile' || str_starts_with($request->path, '/admin/profile/');
        if (!Sites::multi() || !$request->isPost() || $response->status >= 400 || !$changes) {
            return;
        }
        try {
            Sites::replicateIdentity();
        } catch (Throwable $e) {
            ErrorHandler::report($e);
        }
    }

    /** Before installation only /install answers; everything else is sent there. */
    private function installer(Request $request): Response
    {
        if ($request->path !== '/install') {
            return Response::redirect('/install', 302)->header('Cache-Control', 'no-store');
        }
        try {
            Session::start($request);
            if (!$request->isPost()) {
                return (new InstallController($request))->show();
            }
            if (!Csrf::verify($request)) {
                Session::flash('error', 'The form expired. Please try again.');
                return Response::redirect('/install', 303);
            }
            return (new InstallController($request))->submit();
        } catch (ValidationException $e) {
            return $this->validationResponse($request, $e);
        } catch (Throwable $e) {
            ErrorHandler::report($e);
            Session::flash('error', 'Installation failed: ' . $e->getMessage());
            return Response::redirect('/install', 303);
        }
    }

    private function validationResponse(Request $request, ValidationException $e): Response
    {
        if ($request->wantsJson()) {
            return Response::json(['ok' => false, 'error' => $e->getMessage(), 'fieldErrors' => $e->errors], 422);
        }
        $old = $request->body;
        unset($old['_token'], $old['password'], $old['password_confirmation'], $old['current_password'],
            $old['db_pass'], $old['admin_password'], $old['admin_password_confirmation'], $old['existing_key'],
            $old['secret'], $old['secret_key']);
        Session::flash('_errors', $e->errors);
        Session::flash('_old', $old);
        Session::flash('error', $e->getMessage());
        return Response::back($request);
    }

    private function httpErrorResponse(Request $request, HttpException $e, string $surface): Response
    {
        if ($request->wantsJson()) {
            $message = in_array($e->status, [413, 419], true) ? $e->getMessage() : match ($e->status) {
                403 => 'You do not have permission to do that.',
                404 => 'Not found.',
                405 => 'Method not allowed.',
                429 => $e->getMessage(),
                default => 'Something went wrong. Please try again.',
            };
            return Response::json(['ok' => false, 'error' => $message], $e->status);
        }
        if (in_array($e->status, [413, 419], true)) {
            Session::flash('error', $e->getMessage());
            return Response::back($request, $request->path);
        }
        return (new ErrorController($request))->show($e->status, $surface);
    }

    /**
     * Bare domain ↔ www, to the host of the site address recorded at install.
     */
    private function canonicalRedirect(Request $request): ?string
    {
        if (!config('app.canonical_host_redirect') || PHP_SAPI === 'cli-server') {
            return null;
        }
        if (in_array($request->path, ['/health', '/ready'], true)) {
            return null;
        }
        $site = parse_url((string) config('app.url'));
        $want = strtolower((string) ($site['host'] ?? ''));
        $have = strtolower(explode(':', $request->host())[0]);
        if ($want === '' || $want === $have || in_array($have, ['localhost', '127.0.0.1'], true)) {
            return null;
        }
        $bare = static fn (string $h) => preg_replace('/^www\./', '', $h);
        if ($bare($want) !== $bare($have)) {
            return null; // An unrelated host (staging, IP): leave it alone.
        }
        $scheme = $site['scheme'] ?? 'https';
        $port = isset($site['port']) ? ':' . $site['port'] : '';
        return $scheme . '://' . $want . $port . ($request->server['REQUEST_URI'] ?? $request->path);
    }
}
