<?php

namespace Csgt\Cancerbero\Migration;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Copies legacy permission data into the 8.x tables. Delete-then-insert, so it is
 * idempotent; it never opens a transaction (the caller owns it).
 */
final class Converter
{
    private const CHUNK = 1000;

    private const MAX_DESCRIPTION = 255;

    public function __construct(private ConnectionInterface $db, private LegacyReader $legacy) {}

    /** @return array{modules:int,permissions:int,module_permissions:int,role_module_permissions:int} */
    public function convertPermissions(): array
    {
        $modules = [];
        foreach ($this->db->table('authmodulos')->whereNull('deleted_at')->orderBy('moduloid')->get() as $m) {
            $modules[] = ['name' => (string) $m->nombre, 'description' => $this->description('module', $m->nombre, $m->nombrefriendly)];
        }

        $friendly = [];
        foreach ($this->db->table('authpermisos')->whereNull('deleted_at')->orderBy('permisoid')->get() as $p) {
            $friendly[(int) $p->permisoid] = $p->nombrefriendly;
        }
        $permissions = [];
        foreach ($this->legacy->canonicalPermissions() as $id => $name) {
            $permissions[] = ['name' => $name, 'description' => $this->description('permission', $name, $friendly[$id] ?? ''), 'parent' => null];
        }

        $canonMp = $this->legacy->canonicalModulePermissions();
        $modulePermissions = array_map(fn ($n) => ['name' => $n], array_values($canonMp));

        $roleMp = $this->roleModulePermissions(array_flip($canonMp));

        foreach (['role_module_permissions', 'module_permissions', 'permissions', 'modules'] as $t) {
            $this->db->table($t)->delete();
        }
        foreach ([
            'modules' => $modules,
            'permissions' => $permissions,
            'module_permissions' => $modulePermissions,
            'role_module_permissions' => $roleMp,
        ] as $table => $rows) {
            foreach (array_chunk($rows, self::CHUNK) as $chunk) {
                $this->db->table($table)->insert($chunk);
            }
        }

        return [
            'modules' => count($modules),
            'permissions' => count($permissions),
            'module_permissions' => count($modulePermissions),
            'role_module_permissions' => count($roleMp),
        ];
    }

    /**
     * Converts authmenu into menus (parent_route/route model). Delete-then-insert.
     * Leaf rows (no children) use 'module.permission'; every row WITH children is a header
     * (even if it carried a module-permission) and gets a unique generated 'section.<slug>' key. Rows on dead (missing/soft-deleted) module-permissions, leaf rows on a non-canonical (shadowed or duplicate)
     * module-permission (5.5 never honoured those grants), rows without a
     * usable name, and every descendant of a skipped row are skipped (never promoted).
     * duplicate_routes lists routes shared by several menu rows (route is not unique).
     *
     * @return array{rows:int,skipped:int[],header_keys:array<int,string>,empty_headers:int,duplicate_routes:array<string,int[]>}
     */
    public function convertMenu(): array
    {
        $canon = $this->legacy->allLiveModulePermissionNames();
        $rows = [];
        foreach ($this->db->table('authmenu')->orderBy('menuid')->get() as $r) {
            $rows[(int) $r->menuid] = $r;
        }
        $children = [];
        foreach ($rows as $id => $r) {
            if ($r->padreid !== null) {
                $children[(int) $r->padreid][] = $id;
            }
        }

        foreach ($rows as $id => $r) {
            $seen = [$id => true];
            for ($p = $r->padreid === null ? null : (int) $r->padreid; $p !== null && isset($rows[$p]); $p = $rows[$p]->padreid === null ? null : (int) $rows[$p]->padreid) {
                if (isset($seen[$p])) {
                    throw new RuntimeException("Menu cycle detected at menuid $id.");
                }
                $seen[$p] = true;
            }
        }

        // Skip: dead module-permission, leaf on a non-canonical (shadowed/duplicate) module-permission
        // (5.5 never honoured it), unusable name, missing parent, or skipped ancestor.
        // Headers (rows with children) are never skipped for being non-canonical.
        $canonical = $this->legacy->canonicalModulePermissions();
        $skipped = [];
        $isSkipped = function (int $id) use (&$isSkipped, &$skipped, $rows, $canon, $canonical, $children): bool {
            if (isset($skipped[$id])) {
                return $skipped[$id];
            }
            $r = $rows[$id];
            $bad = ($r->modulopermisoid !== null && ! isset($canon[(int) $r->modulopermisoid]))
                || ($r->modulopermisoid !== null && ! isset($children[$id]) && ! isset($canonical[(int) $r->modulopermisoid]))
                || trim((string) $r->nombre) === ''
                || ($r->padreid !== null && (! isset($rows[(int) $r->padreid]) || $isSkipped((int) $r->padreid)));

            return $skipped[$id] = $bad;
        };
        $live = [];
        foreach ($rows as $id => $r) {
            if (! $isSkipped($id)) {
                $live[] = $id;
            }
        }
        $skippedIds = array_values(array_diff(array_keys($rows), $live));

        // Routes.
        $taken = [];
        foreach ($this->db->table('modules')->pluck('name') as $n) {
            $taken[(string) $n] = true;
        }
        foreach ($canon as $name) {
            $taken[$name] = true;
            $taken[explode('.', $name, 2)[0]] = true;
        }
        $route = [];
        $headerKeys = [];
        $emptyHeaders = 0;
        foreach ($live as $id) {
            $r = $rows[$id];
            if ($r->modulopermisoid !== null && ! isset($children[$id])) {
                $route[$id] = $canon[(int) $r->modulopermisoid];
            }
        }
        foreach ($live as $id) {
            $r = $rows[$id];
            if (isset($route[$id])) {
                continue;
            }
            $base = 'section.'.Str::slug((string) $r->nombre);
            $key = $base;
            for ($i = 2; isset($taken[$key]); $i++) {
                $key = $base.'-'.$i;
            }
            $taken[$key] = true;
            $route[$id] = $headerKeys[$id] = $key;
            if (! array_filter($children[$id] ?? [], fn ($c) => ! $skipped[$c])) {
                $emptyHeaders++;
            }
        }

        $out = [];
        $byRoute = [];
        foreach ($live as $id) {
            $r = $rows[$id];
            if (mb_strlen((string) $r->nombre) > self::MAX_DESCRIPTION) {
                throw new RuntimeException("Menu name of menuid $id exceeds ".self::MAX_DESCRIPTION.' characters.');
            }
            $byRoute[$route[$id]][] = $id;
            $out[] = [
                'parent_route' => $r->padreid === null ? null : $route[(int) $r->padreid],
                'name' => (string) $r->nombre,
                'order' => (int) $r->orden,
                'route' => $route[$id],
                'icon' => ($r->icono === null || $r->icono === '') ? null : (string) $r->icono,
                'has_children' => isset($headerKeys[$id]),
                'created_at' => $this->date($r->created_at ?? null),
                'updated_at' => $this->date($r->updated_at ?? null),
            ];
        }

        $this->db->table('menus')->delete();
        foreach (array_chunk($out, self::CHUNK) as $chunk) {
            $this->db->table('menus')->insert($chunk);
        }

        return [
            'rows' => count($out),
            'skipped' => $skippedIds,
            'header_keys' => $headerKeys,
            'empty_headers' => $emptyHeaders,
            'duplicate_routes' => array_filter($byRoute, fn ($ids) => count($ids) > 1),
        ];
    }

    /** @param array<string,int> $mpIdByName */
    private function roleModulePermissions(array $mpIdByName): array
    {
        // Timestamps come from the lowest-id live legacy grant for (rol, canonical modulopermiso).
        $ts = [];
        foreach ($this->db->table('authrolmodulopermisos')->whereNull('deleted_at')->orderBy('rolmodulopermisoid')->get() as $g) {
            $k = ((int) $g->rolid).'|'.((int) $g->modulopermisoid);
            $ts[$k] ??= [$this->date($g->created_at ?? null), $this->date($g->updated_at ?? null)];
        }

        $now = date('Y-m-d H:i:s');
        $rows = [];
        foreach ($this->legacy->effectiveGrants() as $rolId => $names) {
            foreach ($names as $name) {
                [$c, $u] = $ts[$rolId.'|'.$mpIdByName[$name]] ?? [$now, $now];
                $rows[] = ['role_id' => $rolId, 'module_permission' => $name, 'created_at' => $c, 'updated_at' => $u];
            }
        }

        return $rows;
    }

    private function date($v): ?string
    {
        $v = $v === null ? null : (string) $v;

        return ($v === null || $v === '' || str_starts_with($v, '0000-00-00')) ? null : $v;
    }

    private function description(string $kind, string $name, $value): string
    {
        $value = (string) $value;
        if (mb_strlen($value) > self::MAX_DESCRIPTION) {
            throw new RuntimeException("Description of $kind '$name' exceeds ".self::MAX_DESCRIPTION.' characters ('.mb_strlen($value).').');
        }

        return $value;
    }
}
