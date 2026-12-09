<?php

namespace Csgt\Cancerbero\Migration;

use Illuminate\Database\ConnectionInterface;

/**
 * Reads the legacy csgt/cancerbero 5.5 tables (authmodulos, authpermisos, authroles,
 * authmodulopermisos, authrolmodulopermisos) and computes which grants were
 * effective at runtime under 5.5 rules. Uses only the DB connection, no models.
 * Rows with deleted_at set are treated as non-existent (5.5 SoftDeletes).
 */
final class LegacyReader
{
    private ?array $cache = null;

    public function __construct(private ConnectionInterface $db) {}

    /** @return array<int,string> permisoid => nombre, canonical (lowest id per name) only */
    public function canonicalPermissions(): array
    {
        return $this->load()['canonPerms'];
    }

    /** @return array<int,string> modulopermisoid => 'modulo.permiso', canonical rows only */
    public function canonicalModulePermissions(): array
    {
        return $this->load()['canonMp'];
    }

    /** @return array<int,string> modulopermisoid => 'modulo.permiso' for every live row whose module and permiso exist, canonical or not */
    public function allLiveModulePermissionNames(): array
    {
        return $this->load()['allMpNames'];
    }

    /** @return array<int,string[]> rolid => sorted unique module.permission names effective under 5.5 rules */
    public function effectiveGrants(): array
    {
        $d = $this->load();
        $out = [];
        foreach ($d['roles'] as $rolId) {
            $out[$rolId] = [];
        }
        foreach ($d['grants'] as $g) {
            if (isset($d['roles'][$g->rolid]) && isset($d['canonMp'][$g->modulopermisoid])) {
                $out[$g->rolid][$d['canonMp'][$g->modulopermisoid]] = true;
            }
        }
        foreach ($out as $rolId => $names) {
            $names = array_keys($names);
            sort($names, SORT_STRING);
            $out[$rolId] = $names;
        }
        ksort($out);

        return $out;
    }

    /**
     * shadowed_permissions: non-lowest permiso ids sharing a name.
     * dup_module_permissions: non-lowest modulopermiso ids sharing a raw (moduloid, permisoid).
     * orphan_module_permissions: rows whose modulo or permiso is missing.
     * orphan_grants: grants whose modulopermiso or role is missing.
     * dup_grants: non-lowest grant ids sharing (rolid, modulopermisoid).
     * shadowed_grants: grants on an existing module-permission that is not canonical
     *   (shadowed permiso, duplicate row, or orphan module-permission).
     *
     * @return array{shadowed_permissions:int[], dup_module_permissions:int[], orphan_module_permissions:int[], orphan_grants:int[], dup_grants:int[], shadowed_grants:int[]}
     */
    public function report(): array
    {
        $d = $this->load();

        return [
            'shadowed_permissions' => $d['shadowedPerms'],
            'dup_module_permissions' => $d['dupMp'],
            'orphan_module_permissions' => $d['orphanMp'],
            'orphan_grants' => $d['orphanGrants'],
            'dup_grants' => $d['dupGrants'],
            'shadowed_grants' => $d['shadowedGrants'],
        ];
    }

    private function live(string $table, string $order)
    {
        return $this->db->table($table)->whereNull('deleted_at')->orderBy($order)->get();
    }

    private function load(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }

        $modules = [];
        foreach ($this->live('authmodulos', 'moduloid') as $m) {
            $modules[(int) $m->moduloid] = (string) $m->nombre;
        }
        $roles = [];
        foreach ($this->live('authroles', 'rolid') as $r) {
            $roles[(int) $r->rolid] = (int) $r->rolid;
        }

        $canonPerms = [];
        $byName = [];
        $shadowedPerms = [];
        foreach ($this->live('authpermisos', 'permisoid') as $p) {
            $id = (int) $p->permisoid;
            $name = (string) $p->nombre;
            if (isset($byName[$name])) {
                $shadowedPerms[] = $id;
            } else {
                $byName[$name] = $id;
                $canonPerms[$id] = $name;
            }
        }
        $allPerms = [];
        foreach ($this->live('authpermisos', 'permisoid') as $p) {
            $allPerms[(int) $p->permisoid] = (string) $p->nombre;
        }

        $canonMp = [];
        $allMpNames = [];
        $allMp = [];
        $seenRaw = [];
        $seenCanon = [];
        $dupMp = [];
        $orphanMp = [];
        foreach ($this->live('authmodulopermisos', 'modulopermisoid') as $mp) {
            $id = (int) $mp->modulopermisoid;
            $mod = (int) $mp->moduloid;
            $perm = (int) $mp->permisoid;
            $allMp[$id] = true;
            if (! isset($modules[$mod]) || ! isset($allPerms[$perm])) {
                $orphanMp[] = $id;

                continue;
            }
            $allMpNames[$id] = $modules[$mod].'.'.$allPerms[$perm];
            $raw = $mod.'|'.$perm;
            if (isset($seenRaw[$raw])) {
                $dupMp[] = $id;
            }
            $seenRaw[$raw] = true;
            if (isset($canonPerms[$perm]) && ! isset($seenCanon[$raw])) {
                $seenCanon[$raw] = true;
                $canonMp[$id] = $modules[$mod].'.'.$canonPerms[$perm];
            }
        }

        $grants = [];
        $orphanGrants = [];
        $dupGrants = [];
        $shadowedGrants = [];
        $seenGrant = [];
        foreach ($this->live('authrolmodulopermisos', 'rolmodulopermisoid') as $g) {
            $id = (int) $g->rolmodulopermisoid;
            $g->rolid = (int) $g->rolid;
            $g->modulopermisoid = (int) $g->modulopermisoid;
            $grants[] = $g;
            if (! isset($allMp[$g->modulopermisoid]) || ! isset($roles[$g->rolid])) {
                $orphanGrants[] = $id;

                continue;
            }
            $key = $g->rolid.'|'.$g->modulopermisoid;
            if (isset($seenGrant[$key])) {
                $dupGrants[] = $id;
            }
            $seenGrant[$key] = true;
            if (! isset($canonMp[$g->modulopermisoid])) {
                $shadowedGrants[] = $id;
            }
        }

        return $this->cache = [
            'roles' => $roles,
            'canonPerms' => $canonPerms,
            'canonMp' => $canonMp,
            'allMpNames' => $allMpNames,
            'grants' => $grants,
            'shadowedPerms' => $shadowedPerms,
            'dupMp' => $dupMp,
            'orphanMp' => $orphanMp,
            'orphanGrants' => $orphanGrants,
            'dupGrants' => $dupGrants,
            'shadowedGrants' => $shadowedGrants,
        ];
    }
}
