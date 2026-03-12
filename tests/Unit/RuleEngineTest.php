<?php

namespace ESolution\ApprovalFlow\Tests\Unit;

use ESolution\ApprovalFlow\Models\ApprovalRule;
use ESolution\ApprovalFlow\Services\RuleEngine;
use ESolution\ApprovalFlow\Tests\TestCase;

class RuleEngineTest extends TestCase
{
    protected RuleEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->engine = new RuleEngine;
    }

    public function test_returns_null_when_no_rules_exist(): void
    {
        $result = $this->engine->evaluate('invoices', 'create');

        $this->assertNull($result);
    }

    public function test_action_condition_matches_single_action(): void
    {
        ApprovalRule::create([
            'id' => fake()->uuid(),
            'module' => 'invoices',
            'slug' => 'invoice-create',
            'name' => 'Invoice Create',
            'condition_type' => 'action',
            'conditions' => ['action' => 'create'],
            'status' => 'active',
            'priority' => 1,
        ]);

        $rule = $this->engine->evaluate('invoices', 'create');

        $this->assertNotNull($rule);
        $this->assertEquals('invoice-create', $rule->slug);
    }

    public function test_action_condition_matches_action_array(): void
    {
        ApprovalRule::create([
            'id' => fake()->uuid(),
            'module' => 'invoices',
            'slug' => 'invoice-crud',
            'name' => 'Invoice CRUD',
            'condition_type' => 'action',
            'conditions' => ['actions' => ['create', 'update']],
            'status' => 'active',
            'priority' => 1,
        ]);

        $this->assertNotNull($this->engine->evaluate('invoices', 'create'));
        $this->assertNotNull($this->engine->evaluate('invoices', 'update'));
        $this->assertNull($this->engine->evaluate('invoices', 'delete'));
    }

    public function test_field_condition_with_greater_than(): void
    {
        ApprovalRule::create([
            'id' => fake()->uuid(),
            'module' => 'invoices',
            'slug' => 'high-value',
            'name' => 'High Value Invoice',
            'condition_type' => 'field',
            'conditions' => ['field' => 'amount', 'operator' => '>', 'value' => 10000000],
            'status' => 'active',
            'priority' => 1,
        ]);

        $this->assertNotNull($this->engine->evaluate('invoices', 'create', ['amount' => 15000000]));
        $this->assertNull($this->engine->evaluate('invoices', 'create', ['amount' => 5000000]));
    }

    public function test_field_condition_with_in_operator(): void
    {
        ApprovalRule::create([
            'id' => fake()->uuid(),
            'module' => 'invoices',
            'slug' => 'vip-category',
            'name' => 'VIP Category',
            'condition_type' => 'field',
            'conditions' => ['field' => 'category', 'operator' => 'in', 'value' => ['vip', 'enterprise']],
            'status' => 'active',
            'priority' => 1,
        ]);

        $this->assertNotNull($this->engine->evaluate('invoices', 'create', ['category' => 'vip']));
        $this->assertNull($this->engine->evaluate('invoices', 'create', ['category' => 'basic']));
    }

    public function test_field_detail_condition_matches_any_detail_row(): void
    {
        ApprovalRule::create([
            'id' => fake()->uuid(),
            'module' => 'purchase_orders',
            'slug' => 'expensive-item',
            'name' => 'Expensive Item',
            'condition_type' => 'field_detail',
            'conditions' => ['field' => 'item_price', 'operator' => '>=', 'value' => 5000000],
            'status' => 'active',
            'priority' => 1,
        ]);

        $details = [
            ['item_price' => 1000000],
            ['item_price' => 6000000], // This one triggers
            ['item_price' => 2000000],
        ];

        $this->assertNotNull($this->engine->evaluate('purchase_orders', 'create', [], $details));

        $lowDetails = [
            ['item_price' => 1000000],
            ['item_price' => 2000000],
        ];

        $this->assertNull($this->engine->evaluate('purchase_orders', 'create', [], $lowDetails));
    }

    public function test_inactive_rules_are_ignored(): void
    {
        ApprovalRule::create([
            'id' => fake()->uuid(),
            'module' => 'invoices',
            'slug' => 'draft-rule',
            'name' => 'Draft Rule',
            'condition_type' => 'action',
            'conditions' => ['action' => 'create'],
            'status' => 'draft',
            'priority' => 1,
        ]);

        $this->assertNull($this->engine->evaluate('invoices', 'create'));
    }

    public function test_priority_ordering_returns_first_match(): void
    {
        ApprovalRule::create([
            'id' => fake()->uuid(),
            'module' => 'invoices',
            'slug' => 'low-priority',
            'name' => 'Low Priority',
            'condition_type' => 'action',
            'conditions' => ['action' => 'create'],
            'status' => 'active',
            'priority' => 100,
        ]);

        ApprovalRule::create([
            'id' => fake()->uuid(),
            'module' => 'invoices',
            'slug' => 'high-priority',
            'name' => 'High Priority',
            'condition_type' => 'action',
            'conditions' => ['action' => 'create'],
            'status' => 'active',
            'priority' => 1,
        ]);

        $rule = $this->engine->evaluate('invoices', 'create');

        $this->assertEquals('high-priority', $rule->slug);
    }

    public function test_different_modules_are_isolated(): void
    {
        ApprovalRule::create([
            'id' => fake()->uuid(),
            'module' => 'invoices',
            'slug' => 'invoice-rule',
            'name' => 'Invoice Rule',
            'condition_type' => 'action',
            'conditions' => ['action' => 'create'],
            'status' => 'active',
            'priority' => 1,
        ]);

        $this->assertNotNull($this->engine->evaluate('invoices', 'create'));
        $this->assertNull($this->engine->evaluate('purchase_orders', 'create'));
    }
}
