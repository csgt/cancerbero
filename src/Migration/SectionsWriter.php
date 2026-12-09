<?php

namespace Csgt\Cancerbero\Migration;

use Csgt\Cancerbero\CsgtModule;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Rebuilds the app's Sections list (CsgtModule[]) from the 8.x tables, renders it
 * (and the PermissionsSeeder) as PHP source, and proves the app seeders would
 * recreate the same data (roundTrip).
 */
final class SectionsWriter
{
    private const MAX_LINES = 50;

    private ?Collection $sections = null;

    /** @var string[] */
    private array $omitted = [];

    public function __construct(private ConnectionInterface $db) {}

    /** @return Collection<int,CsgtModule> */
    public function sections(): Collection
    {
        if ($this->sections !== null) {
            return $this->sections;
        }

        $descriptions = [];
        foreach ($this->db->table('modules')->get() as $m) {
            $descriptions[(string) $m->name] = (string) $m->description;
        }

        // module => [permission, ...] (module_permissions natural order); a name splits at its LAST '.'.
        $permsOf = [];
        $mpSet = [];
        foreach ($this->db->table('module_permissions')->pluck('name') as $name) {
            $name = (string) $name;
            $pos = strrpos($name, '.');
            if ($pos === false) {
                throw new RuntimeException("module_permission '$name' has no '.'");
            }
            $permsOf[substr($name, 0, $pos)][] = substr($name, $pos + 1);
            $mpSet[$name] = true;
        }

        $rows = $this->db->table('menus')->orderBy('order')->orderBy('id')->get()->all();
        $children = [];
        $roots = [];
        $byId = [];
        $routeKnown = [];
        foreach ($rows as $r) {
            $byId[(int) $r->id] = $r;
            $routeKnown[(string) $r->route] = true;
        }
        foreach ($rows as $r) {
            $p = $r->parent_route === null ? null : (string) $r->parent_route;
            if ($p === null || ! isset($routeKnown[$p])) {
                $roots[] = $r;
            } else {
                $children[$p][] = $r;
            }
        }

        // Roots keep the menu's order (order, id as selected above); every deeper level is alphabetical by name.
        $byName = fn ($a, $b) => $this->compareNames((string) $a->name, (string) $b->name) ?: ((int) $a->id <=> (int) $b->id);
        foreach ($children as &$siblings) {
            usort($siblings, $byName);
        }
        unset($siblings);

        $out = [];
        $menuModules = [];
        $seen = [];
        $visit = function ($r) use (&$visit, &$out, &$seen, &$menuModules, $children, $permsOf, $descriptions, $mpSet) {
            if (isset($seen[(int) $r->id])) {
                return;
            }
            $seen[(int) $r->id] = true;
            $route = (string) $r->route;
            $icon = ($r->icon === null || $r->icon === '') ? null : (string) $r->icon;
            $parent = $r->parent_route === null ? null : (string) $r->parent_route;
            if (isset($mpSet[$route])) {
                $pos = strrpos($route, '.');
                $module = substr($route, 0, $pos);
                $menuModules[$module] = true;
                $out[] = new CsgtModule((string) $r->name, $descriptions[$module] ?? '', $module, (int) $r->order, $icon, $parent, $permsOf[$module], substr($route, $pos + 1));
            } elseif ((bool) $r->has_children) {
                $out[] = new CsgtModule((string) $r->name, '', $route, (int) $r->order, $icon, $parent, []);
            } else {
                throw new RuntimeException("menu {$r->id} route '$route' is neither a module permission nor a header");
            }
            foreach ($children[$route] ?? [] as $c) {
                $visit($c);
            }
        };
        foreach ($roots as $r) {
            $visit($r);
        }
        foreach ($rows as $r) { // cycles / unreachable rows
            $visit($r);
        }

        foreach ($descriptions as $module => $description) {
            if (isset($menuModules[$module])) {
                continue;
            }
            if (empty($permsOf[$module])) {
                $this->omitted[] = $module;

                continue;
            }
            $out[] = new CsgtModule($description, $description, $module, 0, null, null, $permsOf[$module], 0);
        }
        foreach ($permsOf as $module => $_) { // permissions of a module missing from `modules`
            if (! isset($descriptions[$module]) && ! isset($menuModules[$module])) {
                $out[] = new CsgtModule($module, '', $module, 0, null, null, $permsOf[$module], 0);
            }
        }
        sort($this->omitted, SORT_STRING);

        // Menu-less modules (permissions only) go last, alphabetical by name.
        $menu = array_values(array_filter($out, fn ($s) => $s->menuPermission !== 0));
        $noMenu = array_values(array_filter($out, fn ($s) => $s->menuPermission === 0));
        usort($noMenu, fn ($a, $b) => $this->compareNames($a->name, $b->name) ?: strcmp($a->module, $b->module));

        return $this->sections = collect(array_merge($menu, $noMenu));
    }

    /** Case- and accent-insensitive natural comparison (Spanish names: Á, Ñ, ...). */
    private function compareNames(string $a, string $b): int
    {
        $key = static function (string $v): string {
            $t = function_exists('transliterator_transliterate')
                ? transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $v)
                : false;

            return $t !== false && $t !== null ? $t : mb_strtolower($v);
        };

        return strnatcmp($key($a), $key($b));
    }

    /** @return string[] modules that cannot be expressed in Sections (no permissions, no menu entry) */
    public function omittedModules(): array
    {
        $this->sections();

        return $this->omitted;
    }

    public function render(): string
    {
        return $this->renderSections($this->sections());
    }

    /** Renders any CsgtModule list in the Sections.php layout (root comments, menu-less last). */
    public function renderSections(Collection $sections): string
    {
        $q = fn (?string $s) => $s === null ? 'null' : "'".str_replace(['\\', "'"], ['\\\\', "\\'"], $s)."'";
        $lines = [];
        $noMenuStarted = false;
        foreach ($sections as $s) {
            if ($s->menuPermission !== 0 && $s->parentModule === null) {
                $lines[] = '            // '.mb_strtoupper(str_replace(["\r", "\n"], ' ', (string) $s->name));
            } elseif ($s->menuPermission === 0 && ! $noMenuStarted) {
                $noMenuStarted = true;
                $lines[] = '            // SIN MENÚ (solo permisos)';
            }
            $perms = '['.implode(', ', array_map($q, $s->permissions)).']';
            $mp = $s->menuPermission === 0 ? '0' : $q((string) $s->menuPermission);
            $lines[] = '            new CsgtModule('.implode(', ', [
                $q($s->name), $q($s->description), $q($s->module), (string) (int) $s->menuOrder,
                $q($s->icon), $q($s->parentModule), $perms, $mp,
            ]).'),';
        }

        return "<?php\n\nnamespace Database\\Seeders;\n\nuse Csgt\\Cancerbero\\CsgtModule;\n\n"
            ."// new CsgtModule(\$name, \$description, \$module, \$menuOrder, \$icon, \$parentModule, \$permissions, \$menuPermission)\n\n"
            ."class Sections\n{\n    public function get()\n    {\n        return collect([\n"
            .implode("\n", $lines)
            ."\n        ]);\n    }\n}\n";
    }

    public function renderPermissionsSeeder(): string
    {
        $q = fn (?string $s) => $s === null ? 'null' : "'".str_replace(['\\', "'"], ['\\\\', "\\'"], $s)."'";
        $rows = '';
        foreach ($this->db->table('permissions')->get() as $p) {
            $rows .= "            [\n"
                .'                \'name\' => '.$q((string) $p->name).",\n"
                .'                \'parent\' => '.$q($p->parent === null ? null : (string) $p->parent).",\n"
                .'                \'description\' => '.$q((string) $p->description).",\n"
                ."            ],\n";
        }

        return "<?php\n\nnamespace Database\\Seeders;\n\nuse App\\Models\\Permission;\nuse Illuminate\\Database\\Seeder;\n\n"
            ."class PermissionsSeeder extends Seeder\n{\n    public function run()\n    {\n        Permission::truncate();\n\n"
            ."        Permission::insert([\n".$rows."        ]);\n    }\n}\n";
    }

    /** Simulates ModulesSeeder + ModulePermissionsSeeder + MenuSeeder in memory and diffs against the tables. */
    public function roundTrip(): void
    {
        $sections = $this->sections();
        $withPerms = $sections->filter(fn ($s) => $s->permissions !== [])->unique('module');

        $expModules = [];
        $expMps = [];
        foreach ($withPerms as $s) {
            $expModules[] = $s->module."\0".$s->description;
            foreach ($s->permissions as $p) {
                $expMps[] = $s->module.'.'.$p;
            }
        }
        $expMenus = [];
        foreach ($sections as $s) {
            if ($s->menuPermission === 0) {
                continue;
            }
            $expMenus[] = $this->menuKey(
                $s->module.(! empty($s->permissions) ? '.'.$s->menuPermission : ''),
                $s->parentModule ?: null, $s->name, $s->menuOrder, $s->icon, empty($s->permissions)
            );
        }

        $mps = array_map('strval', $this->db->table('module_permissions')->pluck('name')->all());
        $withMp = [];
        foreach ($mps as $n) {
            $withMp[substr($n, 0, strrpos($n, '.'))] = true;
        }
        $actModules = [];
        foreach ($this->db->table('modules')->get() as $m) {
            if (isset($withMp[(string) $m->name])) {
                $actModules[] = $m->name."\0".$m->description;
            }
        }
        $actMenus = [];
        foreach ($this->db->table('menus')->get() as $m) {
            $actMenus[] = $this->menuKey((string) $m->route, $m->parent_route === null ? null : (string) $m->parent_route, (string) $m->name, $m->order, $m->icon, (bool) $m->has_children);
        }

        $errors = [];
        $this->diff($errors, 'modules', $expModules, $actModules);
        $this->diff($errors, 'module_permissions', $expMps, $mps);
        $this->diff($errors, 'menus', $expMenus, $actMenus);
        if ($errors) {
            $extra = count($errors) > self::MAX_LINES ? "\n... and ".(count($errors) - self::MAX_LINES).' more' : '';
            throw new VerificationFailed("Sections round-trip failed:\n".implode("\n", array_slice($errors, 0, self::MAX_LINES)).$extra);
        }
    }

    private function menuKey(string $route, ?string $parent, string $name, $order, $icon, bool $hasChildren): string
    {
        $icon = ($icon === null || $icon === '') ? null : (string) $icon;

        return 'route='.$route.' parent='.($parent ?? '<null>').' name='.$name.' order='.(int) $order
            .' icon='.($icon ?? '<null>').' has_children='.($hasChildren ? 1 : 0);
    }

    private function diff(array &$errors, string $label, array $expected, array $actual): void
    {
        $count = fn (array $a) => array_count_values(array_map('strval', $a));
        $e = $count($expected);
        $a = $count($actual);
        foreach ($e as $k => $n) {
            if (($a[$k] ?? 0) !== $n) {
                $errors[] = "$label: expected ".$n.'x, table has '.($a[$k] ?? 0).'x: '.str_replace("\0", ' | ', (string) $k);
            }
        }
        foreach ($a as $k => $n) {
            if (! isset($e[$k])) {
                $errors[] = "$label: not produced by Sections ($n"."x): ".str_replace("\0", ' | ', (string) $k);
            }
        }
    }
}
