<?php

namespace Csgt\Cancerbero\Migration;

use Illuminate\Database\ConnectionInterface;

/**
 * Post-conversion checks. Expectations are recomputed from the legacy tables only;
 * this class never uses Converter.
 */
final class Verifier
{
    private const MAX_LINES = 50;

    public function __construct(private ConnectionInterface $db, private LegacyReader $legacy) {}

    public function verifyPermissions(): void
    {
        $errors = [];
        $expected = $this->legacy->effectiveGrants();

        $actual = [];
        $seen = [];
        foreach ($this->db->table('role_module_permissions')->orderBy('id')->get() as $r) {
            $role = (int) $r->role_id;
            $name = (string) $r->module_permission;
            $key = $role."\0".$name;
            if (isset($seen[$key])) {
                $errors[] = "role $role: duplicate grant '$name'";
            }
            $seen[$key] = true;
            $actual[$role][$name] = true;
        }

        $mpNames = array_map('strval', $this->db->table('module_permissions')->pluck('name')->all());
        $mpSet = array_flip($mpNames);
        $roleIds = array_unique(array_merge(array_keys($expected), array_keys($actual)));
        sort($roleIds);
        foreach ($roleIds as $role) {
            $want = $expected[$role] ?? [];
            $have = array_keys($actual[$role] ?? []);
            sort($have, SORT_STRING);
            if (! array_key_exists($role, $expected)) {
                $errors[] = "role $role: not in legacy roles table";
            }
            if ($want !== $have) {
                $errors[] = "role $role: missing: ".implode(', ', array_diff($want, $have)).' | extra: '.implode(', ', array_diff($have, $want));
            }
            foreach ($have as $name) {
                if (! isset($mpSet[(string) $name])) {
                    $errors[] = "role $role: grant '$name' is not in module_permissions";
                }
            }
        }

        $canon = array_values($this->legacy->canonicalModulePermissions());
        if (count($mpNames) !== count($canon)) {
            $errors[] = 'module_permissions count '.count($mpNames).' != legacy '.count($canon);
        }
        $this->diffNames($errors, 'module_permissions', $canon, $mpNames);

        $perms = array_map('strval', $this->db->table('permissions')->pluck('name')->all());
        $this->diffNames($errors, 'permissions', array_values($this->legacy->canonicalPermissions()), $perms);

        $modules = $this->db->table('authmodulos')->whereNull('deleted_at')->count();
        $newModules = $this->db->table('modules')->count();
        if ($modules !== $newModules) {
            $errors[] = "modules count $newModules != legacy live $modules";
        }

        $this->fail('Permission verification failed', $errors);
    }

    public function verifyMenu(): void
    {
        $errors = [];
        $names = $this->legacy->allLiveModulePermissionNames();

        $rows = [];
        foreach ($this->db->table('authmenu')->orderBy('menuid')->get() as $r) {
            $rows[(int) $r->menuid] = $r;
        }
        $parentOf = fn ($r) => $r->padreid === null ? null : (int) $r->padreid;
        // A row with children is always a header (even if it carries a module-permission).
        $hasKids = [];
        foreach ($rows as $r) {
            if ($r->padreid !== null) {
                $hasKids[(int) $r->padreid] = true;
            }
        }
        $isHeaderRow = fn ($r) => $r->modulopermisoid === null || isset($hasKids[(int) $r->menuid]);

        $canonical = $this->legacy->canonicalModulePermissions();
        $alive = [];
        $isAlive = function (int $id) use (&$isAlive, &$alive, $rows, $names, $canonical, $hasKids, $parentOf): bool {
            if (isset($alive[$id])) {
                return $alive[$id];
            }
            $alive[$id] = false; // cycle guard
            $r = $rows[$id];
            $ok = ($r->modulopermisoid === null || isset($names[(int) $r->modulopermisoid]))
                && ($r->modulopermisoid === null || isset($hasKids[$id]) || isset($canonical[(int) $r->modulopermisoid]))
                && trim((string) $r->nombre) !== '';
            $p = $parentOf($r);
            if ($ok && $p !== null) {
                $ok = isset($rows[$p]) && $isAlive($p);
            }

            return $alive[$id] = $ok;
        };

        $ident = [];
        $identity = function (int $id) use (&$identity, &$ident, $rows, $names, $parentOf, $isHeaderRow): string {
            if (isset($ident[$id])) {
                return $ident[$id];
            }
            $r = $rows[$id];
            if (! $isHeaderRow($r)) {
                return $ident[$id] = $names[(int) $r->modulopermisoid];
            }
            $p = $parentOf($r);

            return $ident[$id] = 'header:'.$r->nombre.'@'.($p === null ? '' : $identity($p));
        };

        $exp = [];
        $expCount = 0;
        foreach ($rows as $id => $r) {
            if (! $isAlive($id)) {
                continue;
            }
            $expCount++;
            $p = $parentOf($r);
            $exp[$identity($id).' <- '.($p === null ? '(top)' : $identity($p))][] = (int) $r->orden;
        }

        // Actual rows.
        $mpSet = array_flip(array_map('strval', $this->db->table('module_permissions')->pluck('name')->all()));
        $menus = $this->db->table('menus')->orderBy('id')->get()->all();
        $byRoute = [];
        foreach ($menus as $m) {
            if ($m->route !== null) {
                $byRoute[(string) $m->route][] = $m;
            }
        }
        $aIdent = [];
        $actIdentity = function ($m, int $depth = 0) use (&$actIdentity, &$aIdent, $mpSet, $byRoute) {
            if ($m->route !== null && isset($mpSet[(string) $m->route])) {
                return (string) $m->route;
            }
            if ($m->parent_route === null) {
                return 'header:'.$m->name.'@';
            }
            $parent = $byRoute[(string) $m->parent_route][0] ?? null;
            if ($parent === null || $depth > 100) {
                return 'header:'.$m->name.'@?dangling('.$m->parent_route.')';
            }

            return 'header:'.$m->name.'@'.$actIdentity($parent, $depth + 1);
        };

        $routeHasChildren = [];
        foreach ($menus as $m) {
            if ($m->parent_route !== null) {
                $routeHasChildren[(string) $m->parent_route] = true;
            }
        }

        $act = [];
        foreach ($menus as $m) {
            $isLeafRoute = $m->route !== null && isset($mpSet[(string) $m->route]);
            if ($m->route === null) {
                $errors[] = "menu row {$m->id} '{$m->name}': route is NULL";
            }
            if ($m->parent_route !== null) {
                if (! isset($byRoute[(string) $m->parent_route])) {
                    $errors[] = "menu row {$m->id} '{$m->name}': parent_route '{$m->parent_route}' does not exist as a route";
                } else {
                    foreach ($byRoute[(string) $m->parent_route] as $pm) {
                        if (! $pm->has_children) {
                            $errors[] = "menu row {$pm->id} '{$pm->name}': is a parent but has_children is false";
                        }
                    }
                }
            }
            $isHeaderKey = $m->route !== null && ! $isLeafRoute && str_starts_with((string) $m->route, 'section.');
            if ($m->route !== null && ! $isLeafRoute && ! $isHeaderKey) {
                $errors[] = "menu row {$m->id} '{$m->name}': leaf route '{$m->route}' is not in module_permissions";
            }
            if ($isHeaderKey && ! $m->has_children) {
                $errors[] = "menu row {$m->id} '{$m->name}': header '{$m->route}' must have has_children=true";
            }
            $steps = 0;
            for ($c = $m; $c !== null && $c->parent_route !== null; $c = $byRoute[(string) $c->parent_route][0] ?? null) {
                if (++$steps > count($menus) + 1) {
                    $errors[] = "menu row {$m->id} '{$m->name}': parent cycle through '{$c->route}'";

                    break;
                }
            }
            $p = $m->parent_route === null ? '(top)' : ($byRoute[(string) $m->parent_route][0] ?? null);
            $pi = is_string($p) ? $p : ($p === null ? '(?dangling '.$m->parent_route.')' : $actIdentity($p));
            $act[$actIdentity($m).' <- '.$pi][] = (int) $m->order;
        }

        $expHeaders = 0;
        foreach ($rows as $id => $r) {
            if ($isHeaderRow($r) && $isAlive($id)) {
                $expHeaders++;
            }
        }
        $actHeaders = count(array_filter($menus, fn ($m) => $m->route !== null && str_starts_with((string) $m->route, 'section.') && ! isset($mpSet[(string) $m->route])));
        if ($actHeaders !== $expHeaders) {
            $errors[] = "header rows: expected $expHeaders, found $actHeaders (header routed as leaf or lost)";
        }
        if (count($menus) !== $expCount) {
            $errors[] = 'menus has '.count($menus)." rows, expected $expCount";
        }
        $keys = array_unique(array_merge(array_keys($exp), array_keys($act)));
        sort($keys, SORT_STRING);
        foreach ($keys as $k) {
            $e = $exp[$k] ?? [];
            $a = $act[$k] ?? [];
            if (count($e) !== count($a)) {
                $errors[] = "edge $k: expected ".count($e).' row(s), found '.count($a);

                continue;
            }
            sort($e);
            sort($a);
            if ($e !== $a) {
                $errors[] = "edge $k: order expected [".implode(',', $e).'] found ['.implode(',', $a).']';
            }
        }

        $this->fail('Menu verification failed', array_values(array_unique($errors)));
    }

    private function diffNames(array &$errors, string $label, array $want, array $have): void
    {
        $missing = array_diff($want, $have);
        $extra = array_diff($have, $want);
        if ($missing || $extra) {
            $errors[] = "$label: missing: ".implode(', ', $missing).' | extra: '.implode(', ', $extra);
        }
    }

    private function fail(string $title, array $errors): void
    {
        if (! $errors) {
            return;
        }
        $more = count($errors) - self::MAX_LINES;
        $lines = array_slice($errors, 0, self::MAX_LINES);
        if ($more > 0) {
            $lines[] = "…and $more more";
        }
        throw new VerificationFailed($title.":\n".implode("\n", $lines));
    }
}
