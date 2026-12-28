<?php

namespace ESolution\ApprovalFlow\Testing;

use ESolution\ApprovalFlow\Events\ApprovalCompleted;
use ESolution\ApprovalFlow\Events\ApprovalEvent;
use ESolution\ApprovalFlow\Events\ApprovalNeedsAttention;
use ESolution\ApprovalFlow\Events\ApprovalRejected;
use ESolution\ApprovalFlow\Events\ApprovalResubmitted;
use ESolution\ApprovalFlow\Events\ApprovalReturned;
use ESolution\ApprovalFlow\Events\ApprovalStepAdvanced;
use ESolution\ApprovalFlow\Events\ApprovalSubmitted;
use ESolution\ApprovalFlow\Models\ApprovalInstance;
use ESolution\ApprovalFlow\Models\ApprovalTask;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Assert;

/**
 * Test helper for apps. The real engine runs (validation, authorization, tenancy, row locks); events
 * are dispatched in-process after commit (`events.sync`) and captured with Event::fake(), so tests need
 * no outbox worker. Throws outside the testing environment.
 *
 *   $fake = ApprovalFake::fake();
 *   $this->actingAs($hrd)->postJson("/api/approval/{$id}/return", [...]);
 *   $fake->assertReturned($salesman, fn (ApprovalReturned $e) => $e->reason === 'KTP blurred');
 */
final class ApprovalFake
{
    public static function fake(): self
    {
        if (! app()->runningUnitTests() && ! app()->environment('testing')) {
            throw new \LogicException('ApprovalFake can only be used in tests.');
        }
        config(['approval-flow.events.sync' => true]);
        Event::fake(array_values(ApprovalEvent::allTypes()));

        return new self;
    }

    /** The approver's pending task on the subject's open request (to act through WorkflowEngine directly). */
    public function taskFor(Model $subject, string $assigneeId, string $assigneeType = 'user'): ?ApprovalTask
    {
        $instance = $this->instanceFor($subject);

        return $instance === null ? null : ApprovalTask::where('instance_id', $instance->id)
            ->where('assignee_type', $assigneeType)->where('assignee_id', $assigneeId)->where('state', 'pending')->first();
    }

    /** Latest approval instance of the subject. */
    public function instanceFor(Model $subject): ?ApprovalInstance
    {
        return ApprovalInstance::where('approvable_type', $subject->getMorphClass())
            ->where('approvable_id', (string) $subject->getKey())->orderByDesc('created_at')->first();
    }

    /** @param  (callable(ApprovalSubmitted): bool)|null  $callback */
    public function assertSubmitted(Model $subject, ?callable $callback = null): void
    {
        $this->assertFor(ApprovalSubmitted::class, $subject, $callback);
    }

    /** @param  (callable(ApprovalStepAdvanced): bool)|null  $callback */
    public function assertStepAdvanced(Model $subject, ?callable $callback = null): void
    {
        $this->assertFor(ApprovalStepAdvanced::class, $subject, $callback);
    }

    /** @param  (callable(ApprovalCompleted): bool)|null  $callback */
    public function assertCompleted(Model $subject, ?callable $callback = null): void
    {
        $this->assertFor(ApprovalCompleted::class, $subject, $callback);
    }

    /** @param  (callable(ApprovalRejected): bool)|null  $callback */
    public function assertRejected(Model $subject, ?callable $callback = null): void
    {
        $this->assertFor(ApprovalRejected::class, $subject, $callback);
    }

    /** @param  (callable(ApprovalReturned): bool)|null  $callback */
    public function assertReturned(Model $subject, ?callable $callback = null): void
    {
        $this->assertFor(ApprovalReturned::class, $subject, $callback);
    }

    /** @param  (callable(ApprovalResubmitted): bool)|null  $callback */
    public function assertResubmitted(Model $subject, ?callable $callback = null): void
    {
        $this->assertFor(ApprovalResubmitted::class, $subject, $callback);
    }

    /** @param  (callable(ApprovalNeedsAttention): bool)|null  $callback */
    public function assertNeedsAttention(Model $subject, ?callable $callback = null): void
    {
        $this->assertFor(ApprovalNeedsAttention::class, $subject, $callback);
    }

    /** @param  class-string<ApprovalEvent>  $event */
    public function assertNotDispatched(string $event, ?Model $subject = null): void
    {
        Event::assertNotDispatched($event, fn (ApprovalEvent $e) => $subject === null || $this->isFor($e, $subject));
    }

    public function assertNothingDispatched(): void
    {
        foreach (ApprovalEvent::allTypes() as $class) {
            Event::assertNotDispatched($class);
        }
    }

    /**
     * @param  class-string<ApprovalEvent>  $event
     * @return list<ApprovalEvent>
     */
    public function dispatched(string $event, ?Model $subject = null): array
    {
        return Event::dispatched($event, fn (ApprovalEvent $e) => $subject === null || $this->isFor($e, $subject))
            ->map(fn (array $args) => $args[0])->values()->all();
    }

    /** @param  class-string<ApprovalEvent>  $event */
    private function assertFor(string $event, Model $subject, ?callable $callback): void
    {
        $matches = array_filter($this->dispatched($event, $subject), fn (ApprovalEvent $e) => $callback === null || $callback($e));
        Assert::assertNotEmpty($matches, 'The expected ['.class_basename($event).'] event was not dispatched for '.$subject::class.' #'.$subject->getKey().'.');
    }

    private function isFor(ApprovalEvent $event, Model $subject): bool
    {
        return $event->approvableType === $subject->getMorphClass() && $event->approvableId === (string) $subject->getKey();
    }
}
