<?php

namespace ESolution\ApprovalFlow\Tests\Unit;

use ESolution\ApprovalFlow\Models\ApprovalInstance;
use ESolution\ApprovalFlow\Models\ApprovalLog;
use ESolution\ApprovalFlow\Services\AuditService;
use ESolution\ApprovalFlow\Tests\TestCase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class AuditServiceTest extends TestCase
{
    protected AuditService $auditService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->auditService = app(AuditService::class);
    }

    protected function createInstance(array $overrides = []): ApprovalInstance
    {
        return ApprovalInstance::create(array_merge([
            'id' => fake()->uuid(),
            'approvable_type' => 'App\\Models\\Invoice',
            'approvable_id' => fake()->uuid(),
            'workflow_id' => $this->createWorkflowId(),
            'state' => 'pending',
        ], $overrides));
    }

    public function test_log_creates_entry_with_hash_chain(): void
    {
        $instance = $this->createInstance();

        $log = $this->auditService->log(
            instance: $instance,
            action: 'submitted',
            statusFrom: 'none',
            statusTo: 'pending',
        );

        $this->assertInstanceOf(ApprovalLog::class, $log);
        $this->assertEquals('submitted', $log->action);
        $this->assertEquals(str_repeat('0', 64), $log->prev_hash);
        $this->assertNotEmpty($log->entry_hash);
        $this->assertEquals(64, strlen($log->entry_hash)); // SHA-256
    }

    public function test_hash_chain_links_entries(): void
    {
        $instance = $this->createInstance();

        $log1 = $this->auditService->log(
            instance: $instance,
            action: 'submitted',
            statusFrom: 'none',
            statusTo: 'pending',
        );

        $log2 = $this->auditService->log(
            instance: $instance,
            action: 'approved',
            statusFrom: 'pending',
            statusTo: 'approved',
        );

        // Second entry's prev_hash should equal first entry's entry_hash
        $this->assertEquals($log1->entry_hash, $log2->prev_hash);
    }

    public function test_verify_chain_passes_for_valid_chain(): void
    {
        $instance = $this->createInstance();

        $this->auditService->log($instance, 'submitted', 'none', 'pending');
        $this->auditService->log($instance, 'approved', 'pending', 'approved');
        $this->auditService->log($instance, 'completed', 'approved', 'completed');

        $result = $this->auditService->verifyChain($instance->id);

        $this->assertTrue($result['valid']);
        $this->assertEquals(3, $result['count']);
        $this->assertEmpty($result['errors']);
    }

    public function test_verify_chain_detects_tampered_hash(): void
    {
        $instance = $this->createInstance();

        $this->auditService->log($instance, 'submitted', 'none', 'pending');
        $log2 = $this->auditService->log($instance, 'approved', 'pending', 'approved');

        // MySQL/Postgres triggers reject the tampering itself; SQLite has no trigger, so check detection there
        if (DB::getDriverName() !== 'sqlite') {
            $this->expectException(QueryException::class);
        }

        // Tamper with the entry hash directly in DB (bypass AppendOnlyGuard)
        // Savepoint: a trigger error must not abort the outer test transaction (Postgres)
        DB::transaction(fn () => ApprovalLog::withoutEvents(fn () => DB::table(
            config('approval-flow.table_prefix', 'approval_').'logs'
        )->where('id', $log2->id)->update(['entry_hash' => 'tampered_hash_value'])));

        $result = $this->auditService->verifyChain($instance->id);

        $this->assertFalse($result['valid']);
        $this->assertNotEmpty($result['errors']);
    }

    public function test_verify_chain_returns_valid_for_empty_instance(): void
    {
        $result = $this->auditService->verifyChain(fake()->uuid());

        $this->assertTrue($result['valid']);
        $this->assertEquals(0, $result['count']);
    }

    public function test_log_stores_comment_and_metadata(): void
    {
        $instance = $this->createInstance();

        $log = $this->auditService->log(
            instance: $instance,
            action: 'approved',
            statusFrom: 'pending',
            statusTo: 'approved',
            comment: 'Looks good!',
            metadata: ['reason' => 'budget_approved'],
        );

        $this->assertEquals('Looks good!', $log->comment);
        $this->assertEquals(['reason' => 'budget_approved'], $log->metadata);
    }

    public function test_create_checkpoint_returns_null_when_no_logs(): void
    {
        $checkpoint = $this->auditService->createCheckpoint();

        $this->assertNull($checkpoint);
    }

    public function test_create_checkpoint_seals_log_batch(): void
    {
        $instance = $this->createInstance();

        $this->auditService->log($instance, 'submitted', 'none', 'pending');
        $this->auditService->log($instance, 'approved', 'pending', 'approved');

        $checkpoint = $this->auditService->createCheckpoint();

        $this->assertNotNull($checkpoint);
        $this->assertEquals('sealed', $checkpoint->state);
        $this->assertEquals(2, $checkpoint->log_count);
        $this->assertNotNull($checkpoint->sealed_at);
        $this->assertNotEmpty($checkpoint->batch_hash);
    }
}
