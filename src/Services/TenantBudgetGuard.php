<?php

declare(strict_types=1);

namespace AdamBlansett\AiEgressGuard\Services;

use AdamBlansett\AiEgressGuard\Events\TenantAiBudgetExceeded;
use AdamBlansett\AiEgressGuard\Exceptions\TenantAiBudgetExceededException;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Events\Dispatcher;

final class TenantBudgetGuard
{
    /**
     * @param array{
     *     enabled?: bool,
     *     cache_prefix?: string,
     *     default_daily_token_limit?: int|null,
     *     default_monthly_token_limit?: int|null,
     *     default_daily_usd_limit?: float|int|null,
     *     default_monthly_usd_limit?: float|int|null,
     *     tenants?: array<string, array{
     *         daily_token_limit?: int|null,
     *         monthly_token_limit?: int|null,
     *         daily_usd_limit?: float|int|null,
     *         monthly_usd_limit?: float|int|null,
     *     }>,
     * } $budgetConfig
     * @param array<string, array{input_per_1m?: float|int, output_per_1m?: float|int}> $pricing
     */
    public function __construct(
        private readonly CacheRepository $cache,
        private readonly Dispatcher $events,
        private readonly array $budgetConfig = [],
        private readonly array $pricing = [],
    ) {
    }

    public function isEnabled(): bool
    {
        return (bool) ($this->budgetConfig['enabled'] ?? true);
    }

    /**
     * @param array<mixed> $payload
     */
    public function estimateTokens(array $payload, ?int $explicitTokens = null): int
    {
        if ($explicitTokens !== null) {
            return max(0, $explicitTokens);
        }

        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $length = is_string($encoded) ? strlen($encoded) : 0;

        return max(1, (int) ceil($length / 4));
    }

    public function estimateCostUsd(string $model, int $inputTokens, int $outputTokens = 0): float
    {
        $rates = $this->resolveModelPricing($model);
        $inputRate = (float) ($rates['input_per_1m'] ?? 0.0);
        $outputRate = (float) ($rates['output_per_1m'] ?? 0.0);

        $cost = ((max(0, $inputTokens) / 1_000_000) * $inputRate)
            + ((max(0, $outputTokens) / 1_000_000) * $outputRate);

        return round($cost, 8);
    }

    /**
     * @return array{
     *     daily_tokens: int,
     *     monthly_tokens: int,
     *     daily_usd: float,
     *     monthly_usd: float,
     * }
     */
    public function checkAndRecord(
        string $tenantId,
        string $model,
        int $inputTokens,
        int $outputTokens = 0,
        ?float $costUsd = null,
    ): array {
        $totalTokens = max(0, $inputTokens) + max(0, $outputTokens);
        $resolvedCost = $costUsd ?? $this->estimateCostUsd($model, $inputTokens, $outputTokens);

        if ($this->isEnabled()) {
            $this->assertWithinBudget($tenantId, $model, $totalTokens, $resolvedCost);
        }

        return $this->recordUsage($tenantId, $model, $inputTokens, $outputTokens, $resolvedCost);
    }

    public function assertWithinBudget(
        string $tenantId,
        string $model,
        int $additionalTokens = 0,
        float $additionalUsd = 0.0,
    ): void {
        if (! $this->isEnabled()) {
            return;
        }

        $now = CarbonImmutable::now('UTC');
        $usage = $this->getUsage($tenantId, $now);
        $limits = $this->resolveLimitsForTenant($tenantId);

        $checks = [
            [
                'period' => 'daily',
                'metric' => 'tokens',
                'current' => $usage['daily_tokens'],
                'projected' => $usage['daily_tokens'] + max(0, $additionalTokens),
                'limit' => $limits['daily_token_limit'],
            ],
            [
                'period' => 'monthly',
                'metric' => 'tokens',
                'current' => $usage['monthly_tokens'],
                'projected' => $usage['monthly_tokens'] + max(0, $additionalTokens),
                'limit' => $limits['monthly_token_limit'],
            ],
            [
                'period' => 'daily',
                'metric' => 'usd',
                'current' => $usage['daily_usd'],
                'projected' => round($usage['daily_usd'] + max(0.0, $additionalUsd), 8),
                'limit' => $limits['daily_usd_limit'],
            ],
            [
                'period' => 'monthly',
                'metric' => 'usd',
                'current' => $usage['monthly_usd'],
                'projected' => round($usage['monthly_usd'] + max(0.0, $additionalUsd), 8),
                'limit' => $limits['monthly_usd_limit'],
            ],
        ];

        foreach ($checks as $check) {
            $limit = $check['limit'];
            if ($limit === null) {
                continue;
            }

            if ($check['projected'] > $limit) {
                $this->events->dispatch(new TenantAiBudgetExceeded(
                    tenantId: $tenantId,
                    model: $model,
                    period: $check['period'],
                    metric: $check['metric'],
                    currentUsage: $check['current'],
                    projectedUsage: $check['projected'],
                    limit: $limit,
                ));

                throw new TenantAiBudgetExceededException(
                    tenantId: $tenantId,
                    model: $model,
                    period: $check['period'],
                    metric: $check['metric'],
                    currentUsage: $check['current'],
                    projectedUsage: $check['projected'],
                    limit: $limit,
                );
            }
        }
    }

    /**
     * @return array{
     *     daily_tokens: int,
     *     monthly_tokens: int,
     *     daily_usd: float,
     *     monthly_usd: float,
     * }
     */
    public function recordUsage(
        string $tenantId,
        string $model,
        int $inputTokens,
        int $outputTokens = 0,
        ?float $costUsd = null,
    ): array {
        $now = CarbonImmutable::now('UTC');
        $totalTokens = max(0, $inputTokens) + max(0, $outputTokens);
        $resolvedCost = max(0.0, $costUsd ?? $this->estimateCostUsd($model, $inputTokens, $outputTokens));

        $current = $this->getUsage($tenantId, $now);

        $dailyTokens = $current['daily_tokens'] + $totalTokens;
        $monthlyTokens = $current['monthly_tokens'] + $totalTokens;
        $dailyUsd = round($current['daily_usd'] + $resolvedCost, 8);
        $monthlyUsd = round($current['monthly_usd'] + $resolvedCost, 8);

        $dailyTtl = $now->endOfDay()->addHour();
        $monthlyTtl = $now->endOfMonth()->addDay();

        $this->cache->put($this->key($tenantId, 'daily', $now->format('Y-m-d'), 'tokens'), $dailyTokens, $dailyTtl);
        $this->cache->put($this->key($tenantId, 'daily', $now->format('Y-m-d'), 'usd'), $dailyUsd, $dailyTtl);
        $this->cache->put($this->key($tenantId, 'monthly', $now->format('Y-m'), 'tokens'), $monthlyTokens, $monthlyTtl);
        $this->cache->put($this->key($tenantId, 'monthly', $now->format('Y-m'), 'usd'), $monthlyUsd, $monthlyTtl);

        return [
            'daily_tokens' => $dailyTokens,
            'monthly_tokens' => $monthlyTokens,
            'daily_usd' => $dailyUsd,
            'monthly_usd' => $monthlyUsd,
        ];
    }

    /**
     * @return array{
     *     daily_tokens: int,
     *     monthly_tokens: int,
     *     daily_usd: float,
     *     monthly_usd: float,
     * }
     */
    public function getUsage(string $tenantId, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('UTC');

        return [
            'daily_tokens' => (int) $this->cache->get($this->key($tenantId, 'daily', $now->format('Y-m-d'), 'tokens'), 0),
            'monthly_tokens' => (int) $this->cache->get($this->key($tenantId, 'monthly', $now->format('Y-m'), 'tokens'), 0),
            'daily_usd' => (float) $this->cache->get($this->key($tenantId, 'daily', $now->format('Y-m-d'), 'usd'), 0.0),
            'monthly_usd' => (float) $this->cache->get($this->key($tenantId, 'monthly', $now->format('Y-m'), 'usd'), 0.0),
        ];
    }

    public function resetUsage(string $tenantId, ?CarbonImmutable $now = null): void
    {
        $now ??= CarbonImmutable::now('UTC');

        $this->cache->forget($this->key($tenantId, 'daily', $now->format('Y-m-d'), 'tokens'));
        $this->cache->forget($this->key($tenantId, 'daily', $now->format('Y-m-d'), 'usd'));
        $this->cache->forget($this->key($tenantId, 'monthly', $now->format('Y-m'), 'tokens'));
        $this->cache->forget($this->key($tenantId, 'monthly', $now->format('Y-m'), 'usd'));
    }

    /**
     * @return array{
     *     daily_tokens: int|null,
     *     monthly_tokens: int|null,
     *     daily_usd: float|null,
     *     monthly_usd: float|null,
     * }
     */
    public function getRemainingBudget(string $tenantId, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('UTC');
        $usage = $this->getUsage($tenantId, $now);
        $limits = $this->resolveLimitsForTenant($tenantId);

        return [
            'daily_tokens' => $limits['daily_token_limit'] !== null
                ? max(0, $limits['daily_token_limit'] - $usage['daily_tokens'])
                : null,
            'monthly_tokens' => $limits['monthly_token_limit'] !== null
                ? max(0, $limits['monthly_token_limit'] - $usage['monthly_tokens'])
                : null,
            'daily_usd' => $limits['daily_usd_limit'] !== null
                ? max(0.0, round($limits['daily_usd_limit'] - $usage['daily_usd'], 8))
                : null,
            'monthly_usd' => $limits['monthly_usd_limit'] !== null
                ? max(0.0, round($limits['monthly_usd_limit'] - $usage['monthly_usd'], 8))
                : null,
        ];
    }

    /**
     * @return array{
     *     tenant_id: string,
     *     enabled: bool,
     *     period: array{date: string, month: string},
     *     exceeded: bool,
     *     usage: array{
     *         daily_tokens: int,
     *         monthly_tokens: int,
     *         daily_usd: float,
     *         monthly_usd: float,
     *     },
     *     limits: array{
     *         daily_token_limit: int|null,
     *         monthly_token_limit: int|null,
     *         daily_usd_limit: float|null,
     *         monthly_usd_limit: float|null,
     *     },
     *     remaining: array{
     *         daily_tokens: int|null,
     *         monthly_tokens: int|null,
     *         daily_usd: float|null,
     *         monthly_usd: float|null,
     *     },
     *     metrics: array{
     *         daily_tokens: array{used: int, limit: int|null, remaining: int|null, percent_used: float|null, exceeded: bool},
     *         monthly_tokens: array{used: int, limit: int|null, remaining: int|null, percent_used: float|null, exceeded: bool},
     *         daily_usd: array{used: float, limit: float|null, remaining: float|null, percent_used: float|null, exceeded: bool},
     *         monthly_usd: array{used: float, limit: float|null, remaining: float|null, percent_used: float|null, exceeded: bool},
     *     },
     * }
     */
    public function getBudgetStatus(string $tenantId, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('UTC');
        $usage = $this->getUsage($tenantId, $now);
        $limits = $this->resolveLimitsForTenant($tenantId);
        $remaining = $this->getRemainingBudget($tenantId, $now);

        $metrics = [
            'daily_tokens' => $this->buildMetricStatus($usage['daily_tokens'], $limits['daily_token_limit'], $remaining['daily_tokens']),
            'monthly_tokens' => $this->buildMetricStatus($usage['monthly_tokens'], $limits['monthly_token_limit'], $remaining['monthly_tokens']),
            'daily_usd' => $this->buildMetricStatus($usage['daily_usd'], $limits['daily_usd_limit'], $remaining['daily_usd']),
            'monthly_usd' => $this->buildMetricStatus($usage['monthly_usd'], $limits['monthly_usd_limit'], $remaining['monthly_usd']),
        ];

        $exceeded = $metrics['daily_tokens']['exceeded']
            || $metrics['monthly_tokens']['exceeded']
            || $metrics['daily_usd']['exceeded']
            || $metrics['monthly_usd']['exceeded'];

        return [
            'tenant_id' => $tenantId,
            'enabled' => $this->isEnabled(),
            'period' => [
                'date' => $now->format('Y-m-d'),
                'month' => $now->format('Y-m'),
            ],
            'exceeded' => $exceeded,
            'usage' => $usage,
            'limits' => $limits,
            'remaining' => $remaining,
            'metrics' => $metrics,
        ];
    }

    /**
     * @return array{
     *     daily_token_limit: int|null,
     *     monthly_token_limit: int|null,
     *     daily_usd_limit: float|null,
     *     monthly_usd_limit: float|null,
     * }
     */
    public function resolveLimitsForTenant(string $tenantId): array
    {
        $tenantOverrides = is_array($this->budgetConfig['tenants'][$tenantId] ?? null)
            ? $this->budgetConfig['tenants'][$tenantId]
            : [];

        $dailyTokens = array_key_exists('daily_token_limit', $tenantOverrides)
            ? $tenantOverrides['daily_token_limit']
            : ($this->budgetConfig['default_daily_token_limit'] ?? null);

        $monthlyTokens = array_key_exists('monthly_token_limit', $tenantOverrides)
            ? $tenantOverrides['monthly_token_limit']
            : ($this->budgetConfig['default_monthly_token_limit'] ?? null);

        $dailyUsd = array_key_exists('daily_usd_limit', $tenantOverrides)
            ? $tenantOverrides['daily_usd_limit']
            : ($this->budgetConfig['default_daily_usd_limit'] ?? null);

        $monthlyUsd = array_key_exists('monthly_usd_limit', $tenantOverrides)
            ? $tenantOverrides['monthly_usd_limit']
            : ($this->budgetConfig['default_monthly_usd_limit'] ?? null);

        return [
            'daily_token_limit' => $dailyTokens !== null ? (int) $dailyTokens : null,
            'monthly_token_limit' => $monthlyTokens !== null ? (int) $monthlyTokens : null,
            'daily_usd_limit' => $dailyUsd !== null ? (float) $dailyUsd : null,
            'monthly_usd_limit' => $monthlyUsd !== null ? (float) $monthlyUsd : null,
        ];
    }

    /**
     * @return array{input_per_1m?: float|int, output_per_1m?: float|int}
     */
    private function resolveModelPricing(string $model): array
    {
        if (isset($this->pricing[$model]) && is_array($this->pricing[$model])) {
            return $this->pricing[$model];
        }

        foreach ($this->pricing as $configuredModel => $rates) {
            if ($configuredModel !== 'default' && is_array($rates) && str_starts_with($model, (string) $configuredModel)) {
                return $rates;
            }
        }

        return is_array($this->pricing['default'] ?? null)
            ? $this->pricing['default']
            : ['input_per_1m' => 1.0, 'output_per_1m' => 4.0];
    }

    /**
     * @return array{used: int|float, limit: int|float|null, remaining: int|float|null, percent_used: float|null, exceeded: bool}
     */
    private function buildMetricStatus(
        int|float $used,
        int|float|null $limit,
        int|float|null $remaining,
    ): array {
        $percentUsed = null;
        if ($limit !== null) {
            $percentUsed = $limit <= 0
                ? ($used > 0 ? 100.0 : 0.0)
                : round(((float) $used / (float) $limit) * 100, 2);
        }

        return [
            'used' => $used,
            'limit' => $limit,
            'remaining' => $remaining,
            'percent_used' => $percentUsed,
            'exceeded' => $limit !== null && $used > $limit,
        ];
    }

    private function key(string $tenantId, string $period, string $bucket, string $metric): string
    {
        $prefix = (string) ($this->budgetConfig['cache_prefix'] ?? 'ai_egress_guard');

        return sprintf('%s:tenant:%s:%s:%s:%s', $prefix, sha1($tenantId), $period, $bucket, $metric);
    }
}
