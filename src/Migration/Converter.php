<?php

namespace Csgt\Cancerbero\Migration;

use Illuminate\Database\ConnectionInterface;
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
