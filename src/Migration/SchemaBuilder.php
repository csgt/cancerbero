<?php

namespace Csgt\Cancerbero\Migration;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Schema\Blueprint;

/**
 * Creates the 8.x cancerbero tables when absent (idempotent).
 * description columns are 255 (not 50): real legacy nombrefriendly values reach 200 chars.
 */
final class SchemaBuilder
{
    public function __construct(
        private ConnectionInterface $db,
        private string $rolesTable = 'authroles',
        private string $rolesKey = 'rolid',
    ) {}

    public function create(): void
    {
        $s = $this->db->getSchemaBuilder();

        if (! $s->hasTable('modules')) {
            $s->create('modules', function (Blueprint $t) {
                $t->string('name', 50)->primary();
                $t->string('description', 255);
            });
        }
        if (! $s->hasTable('permissions')) {
            $s->create('permissions', function (Blueprint $t) {
                $t->string('name', 50)->primary();
                $t->string('description', 255);
                $t->string('parent')->nullable();
            });
        }
        if (! $s->hasTable('module_permissions')) {
            $s->create('module_permissions', function (Blueprint $t) {
                $t->string('name', 255)->primary();
            });
        }
        if (! $s->hasTable('role_module_permissions')) {
            $s->create('role_module_permissions', function (Blueprint $t) {
                $t->id();
                $t->unsignedInteger('role_id');
                $t->string('module_permission', 255)->index();
                $t->timestamps();
                $t->unique(['role_id', 'module_permission']);
                $t->foreign('role_id')->references($this->rolesKey)->on($this->rolesTable)
                    ->cascadeOnDelete()->cascadeOnUpdate();
            });
        }
        if (! $s->hasTable('menus')) {
            $s->create('menus', function (Blueprint $t) {
                $t->id();
                $t->string('parent_route')->nullable()->index();
                $t->string('name');
                $t->integer('order');
                $t->string('route')->nullable()->index();
                $t->string('icon')->nullable();
                $t->boolean('has_children')->default(false);
                $t->timestamps();
            });
        }
    }
}
