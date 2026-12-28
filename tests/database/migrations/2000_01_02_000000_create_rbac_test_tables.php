<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 2.1 permission resolver fixtures: users with a role -> permissions (laravel-authentication shape) and a
// table for a Spatie-style permission scope.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rbac_roles', fn (Blueprint $t) => $t->id());
        Schema::create('rbac_permissions', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
        });
        Schema::create('rbac_role_permissions', function (Blueprint $t) {
            $t->unsignedBigInteger('roles_id');
            $t->unsignedBigInteger('permissions_id');
            $t->index(['permissions_id', 'roles_id']);
        });
        Schema::create('rbac_users', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('tenant_id')->nullable();
            $t->unsignedBigInteger('roles_id')->nullable()->index();
        });
        Schema::create('rbac_user_grants', function (Blueprint $t) {
            $t->string('user_id');
            $t->string('permission');
            $t->index(['permission', 'user_id']);
        });
    }
};
