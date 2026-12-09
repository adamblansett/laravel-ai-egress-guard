<?php

declare(strict_types=1);

namespace AdamBlansett\AiEgressGuard\Tests\Feature;

use AdamBlansett\AiEgressGuard\Services\TenantBudgetGuard;
use AdamBlansett\AiEgressGuard\Tests\TestCase;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;

final class BudgetStatusCommandTest extends TestCase
{
    public function test_budget_command_outputs_table_for_tenant_with_usage(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-08 09:00:00', 'UTC'));

        $this->app['config']->set('ai-egress-guard.budget.default_daily_token_limit', 10_000);
        $this->app['config']->set('ai-egress-guard.budget.default_monthly_token_limit', 100_000);
        $this->app['config']->set('ai-egress-guard.budget.default_daily_usd_limit', 5.0);
        $this->app['config']->set('ai-egress-guard.budget.default_monthly_usd_limit', 50.0);
        $this->app->forgetInstance(TenantBudgetGuard::class);

        $guard = $this->app->make(TenantBudgetGuard::class);
        $guard->recordUsage('tenant-cli', 'gpt-4o', 2_500, 0, 1.25);

        $exitCode = Artisan::call('ai:egress:budget', ['tenant' => 'tenant-cli']);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('tenant-cli', $output);
        $this->assertStringContainsString('2026-12-08', $output);
        $this->assertStringContainsString('Daily Tokens', $output);
        $this->assertStringContainsString('2,500', $output);
        $this->assertStringContainsString('7,500', $output);
        $this->assertStringContainsString('$1.25', $output);
        $this->assertStringContainsString('$3.75', $output);
        $this->assertStringContainsString('OK', $output);
    }

    public function test_budget_command_outputs_valid_json_for_tenant_with_usage(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-08 09:00:00', 'UTC'));

        $this->app['config']->set('ai-egress-guard.budget.default_daily_token_limit', 10_000);
        $this->app['config']->set('ai-egress-guard.budget.default_monthly_token_limit', 100_000);
        $this->app['config']->set('ai-egress-guard.budget.default_daily_usd_limit', 5.0);
        $this->app['config']->set('ai-egress-guard.budget.default_monthly_usd_limit', 50.0);
        $this->app->forgetInstance(TenantBudgetGuard::class);

        $guard = $this->app->make(TenantBudgetGuard::class);
        $guard->recordUsage('tenant-json', 'gpt-4o', 1_000, 0, 0.50);

        $exitCode = Artisan::call('ai:egress:budget', [
            'tenant' => 'tenant-json',
            '--json' => true,
        ]);

        $this->assertSame(0, $exitCode);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('tenant-json', $decoded['tenant_id']);
        $this->assertTrue($decoded['enabled']);
        $this->assertFalse($decoded['exceeded']);
        $this->assertSame(['date' => '2026-12-08', 'month' => '2026-12'], $decoded['period']);
        $this->assertSame(1_000, $decoded['usage']['daily_tokens']);
        $this->assertSame(9_000, $decoded['remaining']['daily_tokens']);
        $this->assertEqualsWithDelta(0.50, $decoded['usage']['daily_usd'], 0.0001);
        $this->assertEqualsWithDelta(4.50, $decoded['remaining']['daily_usd'], 0.0001);
        $this->assertEqualsWithDelta(10.0, $decoded['metrics']['daily_tokens']['percent_used'], 0.0001);
        $this->assertEqualsWithDelta(10.0, $decoded['metrics']['daily_usd']['percent_used'], 0.0001);
    }

    public function test_budget_command_handles_zero_usage_tenant_in_table_and_json(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-08 09:00:00', 'UTC'));

        $tableExit = Artisan::call('ai:egress:budget', ['tenant' => 'tenant-zero']);
        $tableOutput = Artisan::output();

        $this->assertSame(0, $tableExit);
        $this->assertStringContainsString('tenant-zero', $tableOutput);
        $this->assertStringContainsString('$0.00', $tableOutput);
        $this->assertStringContainsString('0.00%', $tableOutput);
        $this->assertStringContainsString('OK', $tableOutput);

        $jsonExit = Artisan::call('ai:egress:budget', [
            'tenant' => 'tenant-zero',
            '--json' => true,
        ]);

        $this->assertSame(0, $jsonExit);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('tenant-zero', $decoded['tenant_id']);
        $this->assertFalse($decoded['exceeded']);
        $this->assertSame(0, $decoded['usage']['daily_tokens']);
        $this->assertSame(0, $decoded['usage']['monthly_tokens']);
        $this->assertSame(0.0, (float) $decoded['usage']['daily_usd']);
        $this->assertSame(0.0, (float) $decoded['usage']['monthly_usd']);
        $this->assertSame(10_000, $decoded['remaining']['daily_tokens']);
        $this->assertSame(100_000, $decoded['remaining']['monthly_tokens']);
    }

    public function test_budget_command_reports_exceeded_budget_tenant_in_table_and_json(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-08 09:00:00', 'UTC'));

        $this->app['config']->set('ai-egress-guard.budget.tenants.tenant-over', [
            'daily_token_limit' => 1_000,
            'monthly_token_limit' => 5_000,
            'daily_usd_limit' => 1.0,
            'monthly_usd_limit' => 10.0,
        ]);
        $this->app->forgetInstance(TenantBudgetGuard::class);

        $guard = $this->app->make(TenantBudgetGuard::class);
        $guard->recordUsage('tenant-over', 'gpt-4o', 1_500, 0, 1.50);

        $tableExit = Artisan::call('ai:egress:budget', ['tenant' => 'tenant-over']);
        $tableOutput = Artisan::output();

        $this->assertSame(0, $tableExit);
        $this->assertStringContainsString('EXCEEDED', $tableOutput);
        $this->assertStringContainsString('exceeded one or more configured AI budget caps', $tableOutput);

        $jsonExit = Artisan::call('ai:egress:budget', [
            'tenant' => 'tenant-over',
            '--json' => true,
        ]);

        $this->assertSame(0, $jsonExit);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertTrue($decoded['exceeded']);
        $this->assertTrue($decoded['metrics']['daily_tokens']['exceeded']);
        $this->assertTrue($decoded['metrics']['daily_usd']['exceeded']);
        $this->assertFalse($decoded['metrics']['monthly_tokens']['exceeded']);
        $this->assertSame(0, $decoded['remaining']['daily_tokens']);
        $this->assertSame(0.0, (float) $decoded['remaining']['daily_usd']);
        $this->assertEqualsWithDelta(150.0, $decoded['metrics']['daily_tokens']['percent_used'], 0.0001);
    }

    public function test_budget_command_handles_unlimited_caps_and_rejects_empty_tenant(): void
    {
        $this->app['config']->set('ai-egress-guard.budget.tenants.tenant-free', [
            'daily_token_limit' => null,
            'monthly_token_limit' => null,
            'daily_usd_limit' => null,
            'monthly_usd_limit' => null,
        ]);
        $this->app->forgetInstance(TenantBudgetGuard::class);

        $tableExit = Artisan::call('ai:egress:budget', ['tenant' => 'tenant-free']);
        $tableOutput = Artisan::output();

        $this->assertSame(0, $tableExit);
        $this->assertStringContainsString('Unlimited', $tableOutput);
        $this->assertStringContainsString('UNLIMITED', $tableOutput);
        $this->assertStringContainsString('N/A', $tableOutput);

        $this->artisan('ai:egress:budget', ['tenant' => '   '])
            ->assertExitCode(1)
            ->expectsOutputToContain('Tenant identifier cannot be empty.');
    }
}
