<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Core\Audit;
use App\Core\ErrorHandler;
use App\Core\HttpException;
use App\Core\Response;
use App\Core\Session;
use App\Core\Sites;
use App\Core\ValidationException;
use App\Http\AdminController;
use App\Services\SiteManager;
use App\Services\SitePackages;
use Throwable;

/**
 * Admin → Sites: the websites this installation serves, each on its own
 * domain with its own database, all run from this one admin. Requests to
 * /admin/sites always run against the primary database (see Sites::isIdentityPath).
 */
final class SiteController extends AdminController
{
    public function index(): Response
    {
        $this->authorize('sites.manage');
        $content = [];
        foreach (SitePackages::names() ? Sites::all() : [] as $key => $site) {
            try {
                $content[$key] = SitePackages::state($site);
            } catch (Throwable) {
                $content[$key] = null; // its database cannot be reached
            }
        }
        return $this->screen('sites/index', ['title' => 'Sites', 'sites' => Sites::all(), 'multi' => Sites::multi(), 'content' => $content]);
    }

    public function create(): Response
    {
        $this->authorize('sites.manage');
        return $this->screen('sites/edit', ['title' => 'Add a site', 'site' => null, 'narrow' => true]);
    }

    public function store(): Response
    {
        $this->authorize('sites.manage');
        $package = $this->request->str('content');
        if ($package !== '' && !in_array($package, SitePackages::names(), true)) {
            throw ValidationException::with('content', 'Choose one of the listed websites.');
        }
        $key = SiteManager::add($this->request->body, $this->me);
        $site = Sites::get($key);
        Audit::record('created', 'Site', $key, Sites::label((array) $site) . ' (' . ($site['url'] ?? '') . ')');
        if ($package === '') {
            $this->flash('Site added and its database prepared. Point the domain at this hosting account, then switch to the site from the top bar to build its pages.');
            return $this->redirect('/admin/sites');
        }
        try {
            $this->flash('Site added. ' . $this->loadContent($key, $package) . ' Now point the domain at this hosting account.');
        } catch (Throwable $e) {
            ErrorHandler::report($e);
            $this->flash('Site added, but its content could not be loaded. Try again with "Load content" below.', 'error');
        }
        return $this->redirect('/admin/sites');
    }

    /** Put one of the websites that ship with the code live on a site, replacing the pages it holds. */
    public function content(string $key): Response
    {
        $this->authorize('sites.manage');
        $site = Sites::get($key) ?? throw HttpException::notFound();
        $this->flash(Sites::label($site) . ': ' . $this->loadContent($key, $this->request->str('package')));
        return $this->redirect('/admin/sites');
    }

    private function loadContent(string $key, string $package): string
    {
        $back = Sites::current();
        Sites::activate($key);
        try {
            return SitePackages::summary(SitePackages::load($package, (int) $this->me['id']));
        } finally {
            Sites::activate($back);
        }
    }

    public function edit(string $key): Response
    {
        $this->authorize('sites.manage');
        $site = Sites::get($key) ?? throw HttpException::notFound();
        return $this->screen('sites/edit', ['title' => Sites::label($site), 'site' => $site, 'narrow' => true]);
    }

    public function update(string $key): Response
    {
        $this->authorize('sites.manage');
        $site = Sites::get($key) ?? throw HttpException::notFound();
        SiteManager::update($key, $this->request->body);
        Audit::record('updated', 'Site', $key, Sites::label($site));
        $this->flash('Site saved.');
        return $this->redirect('/admin/sites/' . $key);
    }

    public function destroy(string $key): Response
    {
        $this->authorize('sites.manage');
        $site = Sites::get($key) ?? throw HttpException::notFound();
        SiteManager::remove($key);
        Sites::replicateIdentity();
        if (Session::get(Sites::SESSION_KEY) === $key) {
            Session::forget(Sites::SESSION_KEY);
        }
        Audit::record('deleted', 'Site', $key, Sites::label($site) . ' removed from the registry; database ' . ($site['database']['database'] ?? '') . ' and its files were kept');
        $this->flash('Site removed from this installation. Its database and uploaded files were not deleted.');
        return $this->redirect('/admin/sites');
    }

    /** Copy staff, roles and site access to every site database again. */
    public function sync(): Response
    {
        $this->authorize('sites.manage');
        $done = Sites::replicateIdentity();
        $this->flash($done ? 'Staff accounts copied to ' . count($done) . ' site(s).' : 'There are no other sites to update.');
        return $this->redirect('/admin/sites');
    }

    /** The site switcher in the top bar. Anyone signed in may switch between the sites they have access to. */
    public function switch(): Response
    {
        $key = $this->request->str('site');
        if (!in_array($key, Sites::accessFor($this->me), true)) {
            throw HttpException::forbidden();
        }
        Session::put(Sites::SESSION_KEY, $key);
        // Markets, filters and record ids belong to the site that was open.
        Session::forget('admin_country_id');
        return $this->redirect('/admin');
    }
}
