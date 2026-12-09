<?php

declare(strict_types=1);

namespace AdamBlansett\AiEgressGuard\Tests;

use AdamBlansett\AiEgressGuard\AiEgressGuardServiceProvider;
use AdamBlansett\AiEgressGuard\Facades\AiEgress;
use Carbon\CarbonImmutable;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    /**
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            AiEgressGuardServiceProvider::class,
        ];
    }

    /**
     * @return array<string, class-string>
     */
    protected function getPackageAliases($app): array
    {
        return [
            'AiEgress' => AiEgress::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('ai-egress-guard.mode', 'redact');
        $app['config']->set('ai-egress-guard.budget.enabled', true);
        $app['config']->set('ai-egress-guard.budget.default_daily_token_limit', 10_000);
        $app['config']->set('ai-egress-guard.budget.default_monthly_token_limit', 100_000);
        $app['config']->set('ai-egress-guard.budget.default_daily_usd_limit', 5.0);
        $app['config']->set('ai-egress-guard.budget.default_monthly_usd_limit', 50.0);
    }
}
