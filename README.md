# cancerbero

Cancerbero is a Laravel package to manage access control based on routes and a permissions database table.

| Package Version | Laravel version | Field language | Tree structure | Model Path  |
| --------------- | --------------- | -------------- | -------------- | ----------- |
| 4.x             | 4               | spanish        | ids            | Models/Auth |
| 5.5.x           | >5              | spanish        | ids            | Models/Auth |
| 5.7             | >5              | english        | ids            | Models/Auth |
| 6.x             | >6              | english        | ids            | Models/Auth |
| 7.x             | >6              | english        | names          | Models/Auth |
| 8.x             | >6              | english        | names          | Models      |

## Upgrade guides

### 5.5 -> 8.x

Converts the spanish id-keyed tables (`authmodulos`, `authpermisos`, `authroles`, `authmodulopermisos`, `authrolmodulopermisos`, `authmenu`) into the 8.x name-keyed tables (`modules`, `permissions`, `module_permissions`, `role_module_permissions`, `menus`) with one command. The old tables are never modified.

**Prerequisites**

- The 5.5 tables exist and hold the data (otherwise the command aborts with "5.5 tables not found").
- The roles table (default `authroles`, key `rolid`) exists; `role_module_permissions.role_id` references it.
- Back up the database first.

**Run it**

```
php artisan cancerbero:migrate-schema --dry-run     # verify everything, roll back, write nothing
php artisan cancerbero:migrate-schema               # for real
```

| Option | Default | Meaning |
| --- | --- | --- |
| `--dry-run` | off | Convert and verify, then roll back. No files written, cache untouched. |
| `--force` | off | Required to rerun when `role_module_permissions` already has rows (not needed with `--dry-run`). A rerun wipes every permission/menu edit made after cutover. |
| `--connection=` | default | Database connection to use. |
| `--roles-table=` | `authroles` | Roles table referenced by `role_module_permissions`. |
| `--roles-key=` | `rolid` | Primary key of the roles table. |
| `--seeders-path=` | `database/seeders` | Where `Sections.php` and `PermissionsSeeder.php` are written. |
| `--report=` | none | Also write the summary (counts, skipped items) as JSON. |

**What it does**

0. Rerun guard: if `role_module_permissions` already has rows and neither `--dry-run` nor `--force` is given, exits 1 without changing anything (a rerun wipes edits made after cutover).
1. Preflight (read-only): aborts, listing table and count, if any of `authmodulos`, `authpermisos`, `authmodulopermisos`, `authrolmodulopermisos`, `authroles` has soft-deleted rows (`deleted_at IS NOT NULL`, checked only where the column exists): the converter ignores them, but 5.5 models without `SoftDeletes` still honoured them, so restore or hard-delete them first. Also aborts, listing the offenders, if live module names are duplicated or if names would collide in the new name-keyed tables once compared case-, accent- and trailing-space-insensitively (`modules.name`, `permissions.name`, `module_permissions.name`). Fix the legacy data and rerun.
2. Creates any absent 8.x table. DDL is executed OUTSIDE the transaction because MySQL commits DDL implicitly; creating empty absent tables is harmless (also under `--dry-run`).
3. In one transaction: converts permissions and menu, then verifies that every role has exactly the grants it effectively had under 5.5 rules, that the menu is equivalent, and that the generated `Sections` reproduce the tables (round trip). Any failure rolls back, prints why and exits 1. Rollback only needs the new tables emptied; the old tables are untouched.
4. After commit, writes `Sections.php` and `PermissionsSeeder.php`. An existing file with different content is never overwritten: the new content goes to `<file>.new` and a warning is printed. Identical files are left alone. Then the cache is flushed (if a cache is bound).

The command is idempotent: rerunning (with `--force`) yields identical counts and writes nothing new. A rerun DELETES and re-inserts all rows of the new tables, so manual edits to them are overwritten; that is why it needs `--force` once `role_module_permissions` has rows. Run the application's pending `php artisan migrate` BEFORE the command, and from cutover on write permission changes to `module_permissions`/`role_module_permissions`, not to the `auth*` tables.

Notes: `--dry-run` still creates absent empty tables (DDL) and may write the `--report` JSON. The cache flush clears the WHOLE default cache store, not only menu keys (if that store is a Redis shared with sessions or queues, users are logged out / jobs may be lost). Relative `--seeders-path`/`--report` are resolved against the application base path. If the files cannot be written after the commit, the command prints "Migration committed, but seeders were NOT written" and exits 1; rerun with a writable path.

**What is skipped, and why** (all listed in the output)

- Shadowed permission ids: several `authpermisos` rows with the same name; only the lowest id is kept (5.5 resolved by name).
- Duplicate module-permissions (same module and permission) and orphan module-permissions (missing module or permission).
- Orphan grants (missing role or module-permission), duplicate grants, and grants sitting on a non-canonical module-permission. They were not effective under 5.5.
- Dead menu rows: rows on soft-deleted/missing module-permissions, LEAF rows on a non-canonical (shadowed or duplicate) module-permission (5.5 never honoured those grants, so converting them would show new menu entries), rows without a name, and ALL their descendants (never promoted to the parent level; a WARN lists the ids).
- Modules with no permissions and no menu entry cannot be expressed in `Sections.php` and are listed as omitted; they are still in `modules`.
- Routes shared by several menu rows are reported (WARN); `route` is not unique.

**Menu header rule.** A menu row with children is always a header and gets a generated unique `section.<slug>` route, even when it carried a module-permission in 5.5. Leaf rows use their `module.permission` name.

**After the command (manual steps)**

1. Switch models and call sites to the 8.x ones (`App\Models\Module`, `Permission`, `ModulePermission`, `Role`, `RoleModulePermission`; see `php artisan make:csgtcancerbero`), and update `composer.json` to `csgt/cancerbero ^8.0`.
2. Put the generated `Sections.php` and `PermissionsSeeder.php` in `database/seeders` and use them with the 8.x seeders (`ModulesSeeder`, `ModulePermissionsSeeder`, `MenuSeeder`) so the data stays reproducible.
3. Remove the `menu` middleware from routes if present, then deploy and review the report (skipped items, empty headers, roles with 0 grants).

### 6.x -> 7.x

1. Update `composer.json` to the new versions

```
"csgt/cancerbero": "^7.0",
"csgt/menu": "^7.0",
"csgt/ui": "^3.0",
"csgt/utils": "^8.0",
```

2. Publish and run migrations

```
php artisan vendor:publish --tag=migrations
php artisan migrate
```

3. Modify `PermissionSeeder`, `ModulePermissionsSeeder`, `MenuSeeder`, `GodSeeder`, `InitialSeeder` seeders for new schema. You may copy them from
   `\packages\ui\src\Auth\stubs\seeders\`

4. Update `\database\seeds\CsgtModule.php` for new schema. You may copy it from
   `\packages\cancerbero\src\`

5. Remove `menu` middleware from routes (if they exist)
