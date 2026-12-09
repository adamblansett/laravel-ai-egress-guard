<?php

declare(strict_types=1);

namespace AdamBlansett\AiEgressGuard\Console\Commands;

use AdamBlansett\AiEgressGuard\Services\TenantBudgetGuard;
use Illuminate\Console\Command;

final class BudgetStatusCommand extends Command
{
    /** @var string */
    protected $signature = 'ai:egress:budget
        {tenant : The tenant identifier to inspect}
        {--json : Output budget status as JSON}';

    /** @var string */
    protected $description = 'Display current daily and monthly AI token and USD spend against configured budget caps for a tenant';

    public function handle(TenantBudgetGuard $budgetGuard): int
    {
        $tenantId = trim((string) $this->argument('tenant'));
        if ($tenantId === '') {
            $this->error('Tenant identifier cannot be empty.');

            return self::FAILURE;
        }

        $status = $budgetGuard->getBudgetStatus($tenantId);

        if ((bool) $this->option('json')) {
            $this->line(json_encode(
                $status,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
            ));

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'AI Egress Budget Status for tenant "%s" (UTC %s)',
            $status['tenant_id'],
            $status['period']['date'],
        ));

        if (! $status['enabled']) {
            $this->warn('Budget enforcement is currently disabled in configuration.');
        }

        $metricDefinitions = [
            'daily_tokens' => ['label' => 'Daily Tokens', 'type' => 'tokens'],
            'monthly_tokens' => ['label' => 'Monthly Tokens', 'type' => 'tokens'],
            'daily_usd' => ['label' => 'Daily USD', 'type' => 'usd'],
            'monthly_usd' => ['label' => 'Monthly USD', 'type' => 'usd'],
        ];

        $rows = [];
        foreach ($metricDefinitions as $key => $definition) {
            $metric = $status['metrics'][$key];
            $rows[] = [
                $definition['label'],
                $this->formatAmount($metric['used'], $definition['type']),
                $metric['limit'] !== null ? $this->formatAmount($metric['limit'], $definition['type']) : 'Unlimited',
                $metric['remaining'] !== null ? $this->formatAmount($metric['remaining'], $definition['type']) : 'Unlimited',
                $metric['percent_used'] !== null ? sprintf('%.2f%%', $metric['percent_used']) : 'N/A',
                $this->resolveMetricBadge($metric),
            ];
        }

        $this->table(
            ['Metric', 'Used', 'Limit', 'Remaining', 'Utilization', 'Status'],
            $rows,
        );

        if ($status['exceeded']) {
            $this->warn(sprintf('Tenant "%s" has exceeded one or more configured AI budget caps.', $status['tenant_id']));
        }

        return self::SUCCESS;
    }

    private function formatAmount(int|float $value, string $type): string
    {
        if ($type === 'tokens') {
            return number_format((int) $value);
        }

        $formatted = rtrim(number_format((float) $value, 6, '.', ''), '0');
        if (str_ends_with($formatted, '.')) {
            $formatted .= '00';
        } elseif (strlen((string) strrchr($formatted, '.')) === 2) {
            $formatted .= '0';
        }

        return '$' . $formatted;
    }

    /**
     * @param array{used: int|float, limit: int|float|null, remaining: int|float|null, percent_used: float|null, exceeded: bool} $metric
     */
    private function resolveMetricBadge(array $metric): string
    {
        if ($metric['limit'] === null) {
            return 'UNLIMITED';
        }

        if ($metric['exceeded']) {
            return 'EXCEEDED';
        }

        if ($metric['remaining'] !== null && (float) $metric['remaining'] <= 0.0) {
            return 'AT LIMIT';
        }

        return 'OK';
    }
}
