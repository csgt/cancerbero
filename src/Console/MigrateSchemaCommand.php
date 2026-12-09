<?php

namespace Csgt\Cancerbero\Console;

use Csgt\Cancerbero\Migration\Converter;
use Csgt\Cancerbero\Migration\LegacyReader;
use Csgt\Cancerbero\Migration\SchemaBuilder;
use Csgt\Cancerbero\Migration\SectionsWriter;
use Csgt\Cancerbero\Migration\VerificationFailed;
use Csgt\Cancerbero\Migration\Verifier;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Converts the csgt/cancerbero 5.5 tables (auth*) into the 8.x name-keyed tables.
 */
class MigrateSchemaCommand extends Command
{
    protected $signature = 'cancerbero:migrate-schema
        {--dry-run : Run everything and verify, then roll back and write nothing}
        {--force : Allow a rerun when role_module_permissions already has rows (wipes every edit made after cutover)}
        {--connection= : Database connection (default connection when omitted)}
        {--roles-table=authroles : Roles table referenced by role_module_permissions}
        {--roles-key=rolid : Primary key of the roles table}
        {--seeders-path=database/seeders : Where Sections.php and PermissionsSeeder.php are written}
        {--report= : Write the summary as JSON to this path}';

    protected $description = 'Migrate cancerbero 5.5 tables to the 8.x schema (name-keyed), verify, and generate seeders';

    private const LEGACY = ['authmodulos', 'authpermisos', 'authroles', 'authmodulopermisos', 'authrolmodulopermisos', 'authmenu'];

    private const NEW_TABLES = ['modules', 'permissions', 'module_permissions', 'role_module_permissions', 'menus'];

    /** 5.5 tables whose soft-deleted rows the converter ignores (this app's 5.5 models may not have honoured deleted_at). */
    private const SOFT_DELETE_CHECKED = ['authmodulos', 'authpermisos', 'authmodulopermisos', 'authrolmodulopermisos', 'authroles'];

    protected function connection(): ConnectionInterface
    {
        return DB::connection($this->option('connection') ?: null);
    }

    public function handle(): int
    {
        $db = $this->connection();
        $dry = (bool) $this->option('dry-run');

        $schema = $db->getSchemaBuilder();
        foreach (self::LEGACY as $t) {
            if (! $schema->hasTable($t)) {
                $this->error("5.5 tables not found (missing `$t`). Nothing was changed.");

                return 1;
            }
        }

        if (! $dry && ! $this->option('force') && $schema->hasTable('role_module_permissions')
            && $db->table('role_module_permissions')->exists()) {
            $this->error('role_module_permissions already has rows; nothing was changed.');
            $this->line('A rerun deletes and re-creates modules, permissions, module_permissions, role_module_permissions and menus');
            $this->line('from the 5.5 tables, wiping every permission/menu edit made after cutover. Use --dry-run to check, or --force to rerun anyway.');

            return 1;
        }

        $legacy = new LegacyReader($db);
        $problems = $this->preflight($db, $legacy);
        if ($problems) {
            $this->error('Preflight failed; nothing was changed. Fix these legacy data issues first:');
            foreach ($problems as $p) {
                $this->line("  - $p");
            }

            return 1;
        }

        $this->line('Creating absent 8.x tables (DDL runs outside the transaction; MySQL commits DDL implicitly. Empty absent tables are harmless'.($dry ? ', also under --dry-run' : '').').');
        try {
            (new SchemaBuilder($db, $this->option('roles-table'), $this->option('roles-key')))->create();
        } catch (Throwable $e) {
            $this->error('Could not create tables: '.$e->getMessage());

            return 1;
        }

        $result = [];
        $writer = new SectionsWriter($db);
        try {
            $db->transaction(function () use ($db, $legacy, $writer, $dry, &$result) {
                $converter = new Converter($db, $legacy);
                $verifier = new Verifier($db, $legacy);
                $counts = $converter->convertPermissions();
                $menu = $converter->convertMenu();
                $verifier->verifyPermissions();
                $verifier->verifyMenu();
                $writer->roundTrip();
                $result = ['counts' => $counts, 'menu' => $menu];
                if ($dry) {
                    throw new DryRunRollback;
                }
            });
        } catch (DryRunRollback) {
            // rolled back on purpose
        } catch (VerificationFailed $e) {
            $this->error('Verification FAILED; rolled back, old tables untouched.');
            $this->line($e->getMessage());

            return 1;
        } catch (Throwable $e) {
            $this->error('Migration failed; rolled back, old tables untouched: '.$e->getMessage());

            return 1;
        }

        $summary = $this->summary($legacy, $writer, $result);
        $this->print($summary);
        if ($path = $this->option('report')) {
            try {
                $this->atomicWrite($this->resolvePath($path), json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            } catch (Throwable $e) {
                $this->warn('Could not write report: '.$e->getMessage());
            }
        }

        if ($dry) {
            $this->info('Dry run: everything verified and rolled back; no files written, cache untouched.');

            return 0;
        }

        try {
            $dir = rtrim($this->resolvePath((string) $this->option('seeders-path')), '/');
            if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
                throw new RuntimeException("cannot create directory $dir");
            }
            $this->writeSafe("$dir/Sections.php", $writer->render());
            $this->writeSafe("$dir/PermissionsSeeder.php", $writer->renderPermissionsSeeder());
        } catch (Throwable $e) {
            $this->error('Migration committed, but seeders were NOT written: '.$e->getMessage());
            $this->line('The database is migrated and verified; rerun the command (idempotent) with a writable --seeders-path to generate the files.');

            return 1;
        }

        try {
            if ($this->laravel && $this->laravel->bound('cache')) {
                $this->laravel->make('cache')->flush();
                $this->line('Cache flushed.');
            }
        } catch (Throwable $e) {
            $this->warn('Cache flush failed (migration unaffected): '.$e->getMessage());
        }

        return 0;
    }

    private function canon(string $s): string
    {
        return mb_strtolower(Str::ascii(rtrim($s)));
    }

    /** @return string[] */
    private function preflight(ConnectionInterface $db, LegacyReader $legacy): array
    {
        $problems = [];
        $schema = $db->getSchemaBuilder();
        foreach (self::SOFT_DELETE_CHECKED as $t) {
            if ($schema->hasColumn($t, 'deleted_at') && ($n = $db->table($t)->whereNotNull('deleted_at')->count()) > 0) {
                $problems[] = "$t has $n soft-deleted row(s) (deleted_at IS NOT NULL); the converter ignores them but 5.5 models without SoftDeletes still honoured them. Restore (deleted_at = NULL) or hard-delete them first";
            }
        }
        $names = [];
        foreach ($db->table('authmodulos')->whereNull('deleted_at')->orderBy('moduloid')->pluck('nombre') as $n) {
            $names[(string) $n] = ($names[(string) $n] ?? 0) + 1;
        }
        foreach ($names as $n => $c) {
            if ($c > 1) {
                $problems[] = "module name `$n` is used by $c live modules";
            }
        }
        $sets = [
            'modules.name' => array_keys($names),
            'permissions.name' => array_values($legacy->canonicalPermissions()),
            'module_permissions.name' => array_values($legacy->canonicalModulePermissions()),
        ];
        foreach ($sets as $label => $list) {
            $by = [];
            foreach (array_unique($list) as $n) {
                $by[$this->canon((string) $n)][] = (string) $n;
            }
            foreach ($by as $group) {
                if (count($group) > 1) {
                    $problems[] = "$label collision (case/accent/trailing-space insensitive): `".implode('`, `', $group).'`';
                }
            }
        }

        return $problems;
    }

    private function summary(LegacyReader $legacy, SectionsWriter $writer, array $result): array
    {
        $grants = $legacy->effectiveGrants();
        $menu = $result['menu'];

        return [
            'counts' => $result['counts'] + [
                'menus' => $menu['rows'],
                'header_rows' => count($menu['header_keys']),
            ],
            'legacy_skipped' => $legacy->report(),
            'menu_skipped_ids' => $menu['skipped'],
            'duplicate_routes' => $menu['duplicate_routes'],
            'empty_headers' => $menu['empty_headers'],
            'omitted_modules' => $writer->omittedModules(),
            'roles_checked' => count($grants),
            'roles_with_zero_grants' => count(array_filter($grants, fn ($g) => ! $g)),
            'verification' => 'OK',
        ];
    }

    private function print(array $s): void
    {
        $this->table(['item', 'count'], array_map(fn ($k, $v) => [$k, $v], array_keys($s['counts']), $s['counts']));

        foreach ($s['legacy_skipped'] as $kind => $ids) {
            if ($ids) {
                $this->line("Skipped $kind (".count($ids).'): '.implode(', ', $ids));
            }
        }
        if ($s['menu_skipped_ids']) {
            $this->warn('Skipped menu ids ('.count($s['menu_skipped_ids']).'): '.implode(', ', $s['menu_skipped_ids']).'. Their descendants are skipped too (never promoted).');
        }
        foreach ($s['duplicate_routes'] as $route => $ids) {
            $this->warn("Duplicate route `$route` shared by menu ids: ".implode(', ', $ids));
        }
        $this->line('Empty headers: '.$s['empty_headers']);
        $this->line('Modules omitted from Sections (no permissions, no menu): '.($s['omitted_modules'] ? implode(', ', $s['omitted_modules']) : 'none'));
        $this->line("Roles checked: {$s['roles_checked']}; roles with 0 effective grants: {$s['roles_with_zero_grants']}");
        $this->info('Verification: '.$s['verification']);
    }

    private function resolvePath(string $path): string
    {
        if ($path === '' || $path[0] === '/' || preg_match('#^[A-Za-z]:[\\\\/]#', $path)) {
            return $path;
        }

        return function_exists('base_path') && $this->laravel && method_exists($this->laravel, 'basePath')
            ? base_path($path)
            : getcwd().'/'.$path;
    }

    /** Writes to a temp file in the same directory, then renames over the target. */
    private function atomicWrite(string $path, string $content): void
    {
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException("cannot create directory $dir");
        }
        $tmp = $path.'.tmp'.getmypid();
        if (@file_put_contents($tmp, $content) === false) {
            @unlink($tmp);
            throw new RuntimeException("cannot write $path");
        }
        if (! @rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException("cannot move temp file to $path");
        }
    }

    private function writeSafe(string $path, string $content): void
    {
        if (! file_exists($path)) {
            $this->atomicWrite($path, $content);
            $this->line("Wrote $path");
        } elseif (file_get_contents($path) === $content) {
            $this->line("Unchanged $path");
        } else {
            $this->atomicWrite("$path.new", $content);
            $this->warn("$path exists and differs; not overwritten. Wrote $path.new instead.");
        }
    }
}

/** @internal thrown to roll the transaction back on --dry-run */
final class DryRunRollback extends RuntimeException {}
