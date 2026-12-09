<?php

declare(strict_types=1);

namespace AdamBlansett\AiEgressGuard\Tests\Unit;

use AdamBlansett\AiEgressGuard\Events\TenantAiBudgetExceeded;
use AdamBlansett\AiEgressGuard\Exceptions\TenantAiBudgetExceededException;
use AdamBlansett\AiEgressGuard\Services\TenantBudgetGuard;
use AdamBlansett\AiEgressGuard\Tests\TestCase;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;

final class TenantBudgetGuardTest extends TestCase
{
    public function test_it_tracks_and_enforces_daily_token_cap_and_dispatches_event(): void
    {
        Event::fake([TenantAiBudgetExceeded::class]);

        $this->app['config']->set('ai-egress-guard.budget.default_daily_token_limit', 1000);
        $this->app->forgetInstance(TenantBudgetGuard::class);

        $guard = $this->app->make(TenantBudgetGuard::class);

        $usage = $guard->checkAndRecord('tenant-alpha', 'gpt-4o-mini', 700);
        $this->assertSame(700, $usage['daily_tokens']);

        try {
            $guard->checkAndRecord('tenant-alpha', 'gpt-4o-mini', 400);
            $this->fail('Expected TenantAiBudgetExceededException was not thrown.');
        } catch (TenantAiBudgetExceededException $exception) {
            $this->assertSame('tenant-alpha', $exception->tenantId);
            $this->assertSame('daily', $exception->period);
            $this->assertSame('tokens', $exception->metric);
            $this->assertSame(700, $exception->currentUsage);
            $this->assertSame(1100, $exception->projectedUsage);
            $this->assertSame(1000, $exception->limit);
        }

        Event::assertDispatched(TenantAiBudgetExceeded::class, function (TenantAiBudgetExceeded $event): bool {
            return $event->tenantId === 'tenant-alpha'
                && $event->period === 'daily'
                && $event->metric === 'tokens'
                && $event->limit === 1000;
        });
    }

    public function test_it_enforces_monthly_token_cap_across_days(): void
    {
        Event::fake([TenantAiBudgetExceeded::class]);

        $this->app['config']->set('ai-egress-guard.budget.default_daily_token_limit', 2000);
        $this->app['config']->set('ai-egress-guard.budget.default_monthly_token_limit', 2500);
        $this->app->forgetInstance(TenantBudgetGuard::class);

        $guard = $this->app->make(TenantBudgetGuard::class);

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-05 10:00:00', 'UTC'));
        $guard->checkAndRecord('tenant-beta', 'gpt-4o-mini', 1500);

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-06 10:00:00', 'UTC'));
        $usage = $guard->getUsage('tenant-beta');
        $this->assertSame(0, $usage['daily_tokens']);
        $this->assertSame(1500, $usage['monthly_tokens']);

        try {
            $guard->checkAndRecord('tenant-beta', 'gpt-4o-mini', 1200);
            $this->fail('Expected TenantAiBudgetExceededException for monthly token cap.');
        } catch (TenantAiBudgetExceededException $exception) {
            $this->assertSame('monthly', $exception->period);
            $this->assertSame('tokens', $exception->metric);
            $this->assertSame(1500, $exception->currentUsage);
            $this->assertSame(2700, $exception->projectedUsage);
            $this->assertSame(2500, $exception->limit);
        }

        Event::assertDispatched(TenantAiBudgetExceeded::class, function (TenantAiBudgetExceeded $event): bool {
            return $event->period === 'monthly' && $event->metric === 'tokens';
        });
    }

    public function test_it_enforces_daily_and_monthly_usd_caps_with_tenant_overrides(): void
    {
        Event::fake([TenantAiBudgetExceeded::class]);

        $this->app['config']->set('ai-egress-guard.budget.default_daily_token_limit', 10_000_000);
        $this->app['config']->set('ai-egress-guard.budget.default_monthly_token_limit', 50_000_000);
        $this->app['config']->set('ai-egress-guard.budget.tenants.tenant-vip', [
            'daily_usd_limit' => 2.00,
            'monthly_usd_limit' => 3.50,
        ]);
        $this->app->forgetInstance(TenantBudgetGuard::class);

        $guard = $this->app->make(TenantBudgetGuard::class);

        // gpt-4o input is $2.50 / 1M tokens -> 600,000 input tokens = $1.50
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 12:00:00', 'UTC'));
        $day1 = $guard->checkAndRecord('tenant-vip', 'gpt-4o', 600_000);
        $this->assertEqualsWithDelta(1.50, $day1['daily_usd'], 0.0001);

        // Another 400,000 tokens ($1.00) on day 1 exceeds $2.00 daily USD limit
        try {
            $guard->checkAndRecord('tenant-vip', 'gpt-4o', 400_000);
            $this->fail('Expected daily USD cap exception.');
        } catch (TenantAiBudgetExceededException $exception) {
            $this->assertSame('daily', $exception->period);
            $this->assertSame('usd', $exception->metric);
        }

        // Next day: spend $1.50 (total monthly = $3.00)
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 12:00:00', 'UTC'));
        $day2 = $guard->checkAndRecord('tenant-vip', 'gpt-4o', 600_000);
        $this->assertEqualsWithDelta(3.00, $day2['monthly_usd'], 0.0001);

        // Day 3: spend $0.40 (160,000 tokens -> daily $0.40 <= $2.00, monthly $3.40 <= $3.50),
        // then another $0.40 -> daily $0.80 <= $2.00, monthly $3.80 > $3.50 (monthly USD limit)
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-03 12:00:00', 'UTC'));
        $day3 = $guard->checkAndRecord('tenant-vip', 'gpt-4o', 160_000);
        $this->assertEqualsWithDelta(3.40, $day3['monthly_usd'], 0.0001);

        try {
            $guard->checkAndRecord('tenant-vip', 'gpt-4o', 160_000);
            $this->fail('Expected monthly USD cap exception.');
        } catch (TenantAiBudgetExceededException $exception) {
            $this->assertSame('monthly', $exception->period);
            $this->assertSame('usd', $exception->metric);
            $this->assertSame(3.50, $exception->limit);
        }

        Event::assertDispatchedTimes(TenantAiBudgetExceeded::class, 2);
    }

    public function test_it_calculates_remaining_budget_for_zero_partial_and_exceeded_usage(): void
    {
        $this->app['config']->set('ai-egress-guard.budget.default_daily_token_limit', 1000);
        $this->app['config']->set('ai-egress-guard.budget.default_monthly_token_limit', 5000);
        $this->app['config']->set('ai-egress-guard.budget.default_daily_usd_limit', 2.0);
        $this->app['config']->set('ai-egress-guard.budget.default_monthly_usd_limit', 10.0);
        $this->app->forgetInstance(TenantBudgetGuard::class);

        $guard = $this->app->make(TenantBudgetGuard::class);
        $now = CarbonImmutable::parse('2026-12-08 10:00:00', 'UTC');
        CarbonImmutable::setTestNow($now);

        $initial = $guard->getRemainingBudget('tenant-rem', $now);
        $this->assertSame(1000, $initial['daily_tokens']);
        $this->assertSame(5000, $initial['monthly_tokens']);
        $this->assertEqualsWithDelta(2.0, $initial['daily_usd'], 0.0001);
        $this->assertEqualsWithDelta(10.0, $initial['monthly_usd'], 0.0001);

        // Record 400 tokens and $0.50
        $guard->checkAndRecord('tenant-rem', 'gpt-4o', 400, 0, 0.50);
        $partial = $guard->getRemainingBudget('tenant-rem', $now);
        $this->assertSame(600, $partial['daily_tokens']);
        $this->assertSame(4600, $partial['monthly_tokens']);
        $this->assertEqualsWithDelta(1.50, $partial['daily_usd'], 0.0001);
        $this->assertEqualsWithDelta(9.50, $partial['monthly_usd'], 0.0001);

        // Push daily usage past caps via recordUsage -> remaining clamps to 0
        $guard->recordUsage('tenant-rem', 'gpt-4o', 900, 0, 2.00);
        $exceeded = $guard->getRemainingBudget('tenant-rem', $now);
        $this->assertSame(0, $exceeded['daily_tokens']);
        $this->assertSame(3700, $exceeded['monthly_tokens']);
        $this->assertSame(0.0, $exceeded['daily_usd']);
        $this->assertEqualsWithDelta(7.50, $exceeded['monthly_usd'], 0.0001);
    }

    public function test_it_returns_null_remaining_budget_for_unlimited_caps(): void
    {
        $this->app['config']->set('ai-egress-guard.budget.tenants.tenant-unlimited', [
            'daily_token_limit' => null,
            'monthly_token_limit' => 50_000,
            'daily_usd_limit' => null,
            'monthly_usd_limit' => null,
        ]);
        $this->app->forgetInstance(TenantBudgetGuard::class);

        $guard = $this->app->make(TenantBudgetGuard::class);
        $guard->checkAndRecord('tenant-unlimited', 'gpt-4o-mini', 1000);

        $status = $guard->getBudgetStatus('tenant-unlimited');
        $this->assertFalse($status['exceeded']);
        $this->assertNull($status['remaining']['daily_tokens']);
        $this->assertSame(49_000, $status['remaining']['monthly_tokens']);
        $this->assertNull($status['remaining']['daily_usd']);
        $this->assertNull($status['remaining']['monthly_usd']);
        $this->assertNull($status['metrics']['daily_tokens']['percent_used']);
        $this->assertSame(2.0, $status['metrics']['monthly_tokens']['percent_used']);
    }

    public function test_it_computes_budget_status_summary_and_resets_usage(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-08 14:30:00', 'UTC'));

        $this->app['config']->set('ai-egress-guard.budget.default_daily_token_limit', 2000);
        $this->app['config']->set('ai-egress-guard.budget.default_monthly_token_limit', 20_000);
        $this->app['config']->set('ai-egress-guard.budget.default_daily_usd_limit', 4.0);
        $this->app['config']->set('ai-egress-guard.budget.default_monthly_usd_limit', 40.0);
        $this->app->forgetInstance(TenantBudgetGuard::class);

        $guard = $this->app->make(TenantBudgetGuard::class);
        $guard->recordUsage('tenant-status', 'gpt-4o', 500, 0, 1.0);

        $status = $guard->getBudgetStatus('tenant-status');
        $this->assertSame('tenant-status', $status['tenant_id']);
        $this->assertTrue($status['enabled']);
        $this->assertSame(['date' => '2026-12-08', 'month' => '2026-12'], $status['period']);
        $this->assertFalse($status['exceeded']);
        $this->assertSame(500, $status['metrics']['daily_tokens']['used']);
        $this->assertSame(1500, $status['metrics']['daily_tokens']['remaining']);
        $this->assertSame(25.0, $status['metrics']['daily_tokens']['percent_used']);
        $this->assertSame(25.0, $status['metrics']['daily_usd']['percent_used']);

        $guard->resetUsage('tenant-status');
        $afterReset = $guard->getBudgetStatus('tenant-status');
        $this->assertSame(0, $afterReset['usage']['daily_tokens']);
        $this->assertSame(0.0, $afterReset['usage']['daily_usd']);
        $this->assertSame(2000, $afterReset['remaining']['daily_tokens']);
        $this->assertEqualsWithDelta(4.0, $afterReset['remaining']['daily_usd'], 0.0001);
    }

    public function test_it_estimates_tokens_and_model_pricing_and_skips_enforcement_when_disabled(): void
    {
        $this->app['config']->set('ai-egress-guard.budget.enabled', false);
        $this->app['config']->set('ai-egress-guard.budget.default_daily_token_limit', 10);
        $this->app->forgetInstance(TenantBudgetGuard::class);

        $guard = $this->app->make(TenantBudgetGuard::class);

        $this->assertFalse($guard->isEnabled());
        $this->assertSame(42, $guard->estimateTokens(['prompt' => 'ignored'], 42));
        $this->assertGreaterThan(0, $guard->estimateTokens(['prompt' => 'Hello world from Laravel']));

        // Exact pricing: gpt-4o (2.50 input / 10.00 output per 1M)
        $this->assertEqualsWithDelta(2.50, $guard->estimateCostUsd('gpt-4o', 1_000_000, 0), 0.00001);
        // Prefix pricing: gpt-4o-2024-08-06 matches gpt-4o
        $this->assertEqualsWithDelta(1.25, $guard->estimateCostUsd('gpt-4o-2024-08-06', 500_000, 0), 0.00001);
        // Unknown model falls back to default (1.00 input / 4.00 output per 1M)
        $this->assertEqualsWithDelta(5.00, $guard->estimateCostUsd('custom-local-llm', 1_000_000, 1_000_000), 0.00001);

        // Disabled budget still records usage without throwing above limit (10)
        $recorded = $guard->checkAndRecord('tenant-disabled', 'gpt-4o', 500);
        $this->assertSame(500, $recorded['daily_tokens']);
    }
}
