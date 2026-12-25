<?php

namespace ESolution\ApprovalFlow\Tests\Unit;

use ESolution\ApprovalFlow\Drivers\RoleBasedApproverResolver;
use ESolution\ApprovalFlow\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

class RoleBasedApproverResolverTest extends TestCase
{
    public function test_single_role_relation_and_tenant_scope(): void
    {
        Schema::create('rb_roles', fn ($t) => $t->id());
        Schema::create('rb_users', function ($t) {
            $t->id();
            $t->unsignedBigInteger('roles_id')->nullable();
            $t->string('organization_id')->nullable();
        });
        RbRole::insert([['id' => 1], ['id' => 2]]);
        RbUser::insert([
            ['id' => 10, 'roles_id' => 1, 'organization_id' => 'org-a'],
            ['id' => 11, 'roles_id' => 1, 'organization_id' => 'org-b'],
            ['id' => 12, 'roles_id' => 2, 'organization_id' => 'org-a'],
        ]);
        config(['auth.providers.users.model' => RbUser::class, 'approval-flow.tenant_attribute' => 'organization_id']);

        $approvers = (new RoleBasedApproverResolver)->resolve(['role_ids' => [1]], 'org-a');

        $this->assertSame([['type' => 'user', 'id' => '10']], $approvers);
    }
}

class RbRole extends Model
{
    protected $table = 'rb_roles';

    public $timestamps = false;
}

class RbUser extends Model
{
    protected $table = 'rb_users';

    public $timestamps = false;

    public function role(): BelongsTo
    {
        return $this->belongsTo(RbRole::class, 'roles_id');
    }
}
