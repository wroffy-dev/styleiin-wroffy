<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Response;
use App\Http\AdminController;
use App\Services\Manufacturing;

/**
 * Admin → Manufacturing: one set of screens for facilities, capabilities,
 * technology partners, certifications and milestones, driven by the field
 * lists in Manufacturing. The rules (verification before publishing, dates,
 * media) live in the service.
 */
final class ManufacturingController extends AdminController
{
    public function index(): Response
    {
        $this->authorize('manufacturing.view');
        return $this->screen('manufacturing/index', ['title' => 'Manufacturing', 'counts' => Manufacturing::counts()]);
    }

    public function list(string $type): Response
    {
        $this->authorize('manufacturing.view');
        $m = $this->type($type);
        return $this->screen('manufacturing/list', ['title' => $m['label'], 'type' => $type, 'meta' => $m, 'rows' => Manufacturing::adminList($type)]);
    }

    public function create(string $type): Response
    {
        $this->authorize('manufacturing.edit');
        return $this->editor($type, null);
    }

    public function edit(string $type, string $id): Response
    {
        $this->authorize('manufacturing.view');
        return $this->editor($type, $this->find($type, $id));
    }

    public function store(string $type): Response
    {
        $this->authorize('manufacturing.edit');
        $m = $this->type($type);
        $r = Manufacturing::save($type, $this->input($type), null, Auth::can('manufacturing.verify'));
        Audit::record('created', $this->entity($type), $r['id'], null, null, $r['after']);
        $this->flash(trim(ucfirst($m['one']) . ' created. ' . implode(' ', $r['notes'])), $r['notes'] ? 'warning' : 'success');
        return $this->redirect('/admin/manufacturing/' . $type . '/' . $r['id']);
    }

    public function update(string $type, string $id): Response
    {
        $this->authorize('manufacturing.edit');
        $row = $this->find($type, $id);
        $r = Manufacturing::save($type, $this->input($type), $row, Auth::can('manufacturing.verify'));
        Audit::record('updated', $this->entity($type), $r['id'], null, $r['before'], $r['after']);
        $this->flash(trim('Saved. ' . implode(' ', $r['notes'])), $r['notes'] ? 'warning' : 'success');
        return $this->redirect('/admin/manufacturing/' . $type . '/' . $r['id']);
    }

    public function destroy(string $type, string $id): Response
    {
        $this->authorize('manufacturing.delete');
        $m = $this->type($type);
        $row = $this->find($type, $id);
        Manufacturing::trash($type, $row);
        Audit::record('deleted', $this->entity($type), $row['id'], (string) $row[$m['title']]);
        $this->flash('Moved to the recycle bin.');
        return $this->redirect('/admin/manufacturing/' . $type);
    }

    private function editor(string $type, ?array $row): Response
    {
        $m = $this->type($type);
        $title = $row ? (string) $row[$m['title']] : 'New ' . $m['one'];
        return $this->screen('manufacturing/edit', ['title' => $title, 'type' => $type, 'meta' => $m, 'row' => $row,
            'fields' => Manufacturing::fields($type), 'canEdit' => Auth::can('manufacturing.edit'),
            'canVerify' => Auth::can('manufacturing.verify'), 'canDelete' => Auth::can('manufacturing.delete'), 'narrow' => true]);
    }

    /** The posted values of this type's fields (plus status, order, verified). @return array<string, mixed> */
    private function input(string $type): array
    {
        $in = [];
        foreach (array_merge(array_keys(Manufacturing::fields($type)), ['status', 'sort_order', 'verified']) as $key) {
            $in[$key] = $this->request->input($key);
        }
        return $in;
    }

    /** @return array<string, mixed> */
    private function type(string $type): array
    {
        if (!Manufacturing::exists($type)) {
            throw HttpException::notFound();
        }
        return Manufacturing::meta($type);
    }

    /** @return array<string, mixed> */
    private function find(string $type, string $id): array
    {
        $this->type($type);
        $row = Manufacturing::find($type, $this->id($id));
        if (!$row) {
            throw HttpException::notFound();
        }
        return $row;
    }

    private function entity(string $type): string
    {
        return ucfirst((string) Manufacturing::meta($type)['trash']);
    }
}
