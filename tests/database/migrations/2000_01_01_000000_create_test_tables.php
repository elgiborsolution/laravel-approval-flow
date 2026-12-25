<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Test-only tables, created with the package migrations (before the
// RefreshDatabase transaction; MySQL auto-commits DDL).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('test_users', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('tenant_id')->nullable();
            $t->string('password')->nullable();
        });

        foreach (['test_docs', 'test_invoices'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->string('id')->primary();
                $t->string('status_txt')->nullable();
                $t->string('tenant_id')->nullable();
                $t->integer('amount')->default(0);
                $t->timestamps();
            });
        }

        Schema::create('test_org_docs', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('organization_id')->nullable();
            $t->string('status_txt')->nullable();
            $t->timestamps();
        });

        Schema::create('rb_roles', fn (Blueprint $t) => $t->id());
        Schema::create('rb_users', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('roles_id')->nullable();
            $t->string('organization_id')->nullable();
        });
    }
};
