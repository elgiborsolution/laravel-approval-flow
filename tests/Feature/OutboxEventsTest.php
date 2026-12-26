<?php

namespace ESolution\ApprovalFlow\Tests\Feature;

use ESolution\ApprovalFlow\Contracts\IdentityResolver;
use ESolution\ApprovalFlow\Events\ApprovalCompleted;
use ESolution\ApprovalFlow\Events\ApprovalEvent;
use ESolution\ApprovalFlow\Events\ApprovalNeedsAttention;
use ESolution\ApprovalFlow\Events\ApprovalStepAdvanced;
use ESolution\ApprovalFlow\Events\ApprovalSubmitted;
use ESolution\ApprovalFlow\Models\ApprovalOutbox;
use ESolution\ApprovalFlow\Tests\TestCase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use InvalidArgumentException;

class OutboxEventsTest extends TestCase
{
    private function row(string $type, ?string $tenant = 't1', ?array $payload = null): ApprovalOutbox
    {
        return ApprovalOutbox::create([
            'id' => Str::uuid()->toString(), 'tenant_id' => $tenant, 'event_type' => $type, 'max_attempts' => 3,
            'payload' => $payload ?? ['instance_id' => 'i-1', 'approvable_type' => 'invoice', 'approvable_id' => '42', 'state' => 'pending', 'current_step_id' => null],
        ]);
    }

    public function test_each_outbox_type_dispatches_its_event_class_inside_the_rows_tenant(): void
    {
        $seen = [];
        // Laravel resolves listeners by class and interfaces (not parent classes): listen per event class.
        Event::listen(array_values(ApprovalEvent::TYPES), function (ApprovalEvent $e) use (&$seen) {
            $seen[$e::class] = [$e->instanceId, $e->approvableType, $e->approvableId, $e->state, $e->currentStepId,
                $e->tenantId, app(IdentityResolver::class)->getTenantId()];
        });
        foreach (array_keys(ApprovalEvent::TYPES) as $type) {
            $this->row($type);
        }

        $this->artisan('approval:process-outbox')->assertSuccessful();

        $expected = ['i-1', 'invoice', '42', 'pending', null, 't1', 't1'];
        ksort($seen);
        $this->assertSame([
            ApprovalCompleted::class => $expected,
            ApprovalNeedsAttention::class => $expected,
            ApprovalStepAdvanced::class => $expected,
            ApprovalSubmitted::class => $expected,
        ], $seen);
        $this->assertSame(4, ApprovalOutbox::where('status', 'delivered')->count());
        $this->assertNull(app(IdentityResolver::class)->getTenantId(), 'tenant restored');
    }

    public function test_no_string_events_are_dispatched_any_more(): void
    {
        Event::fake();
        $this->row('approval.completed');

        $this->artisan('approval:process-outbox')->assertSuccessful();

        Event::assertDispatched(ApprovalCompleted::class, fn ($e) => $e->instanceId === 'i-1');
        Event::assertNotDispatched('approval.completed');
    }

    public function test_unknown_type_marks_the_row_failed_without_retry(): void
    {
        $row = $this->row('approval.bogus');

        $this->artisan('approval:process-outbox');

        $row->refresh();
        $this->assertSame('failed', $row->status);
        $this->assertSame(1, $row->attempts);
        $this->assertStringContainsString('Unknown approval outbox event type', $row->last_error);
    }

    public function test_malformed_payload_marks_the_row_failed_without_retry(): void
    {
        $row = $this->row('approval.completed', 't1', ['instance_id' => 'i-1', 'state' => 'approved']);

        $this->artisan('approval:process-outbox');

        $row->refresh();
        $this->assertSame('failed', $row->status);
        $this->assertSame(1, $row->attempts);
        $this->assertStringContainsString("Malformed approval outbox payload: 'approvable_type'", $row->last_error);
    }

    public function test_listener_failure_is_retried(): void
    {
        Event::listen(ApprovalCompleted::class, fn () => throw new InvalidArgumentException('listener bug'));
        $row = $this->row('approval.completed');

        $this->artisan('approval:process-outbox');

        $row->refresh();
        $this->assertSame('pending', $row->status);
        $this->assertSame(1, $row->attempts);
    }

    public function test_from_outbox_checks_the_type_against_the_class(): void
    {
        $payload = ['instance_id' => 'i', 'approvable_type' => 't', 'approvable_id' => '1', 'state' => 'approved', 'current_step_id' => 's'];

        $this->assertInstanceOf(ApprovalCompleted::class, ApprovalEvent::fromOutbox('approval.completed', $payload));
        $this->assertSame('s', ApprovalCompleted::fromOutbox('approval.completed', $payload)->currentStepId);

        $this->expectException(InvalidArgumentException::class);
        ApprovalCompleted::fromOutbox('approval.submitted', $payload);
    }
}
