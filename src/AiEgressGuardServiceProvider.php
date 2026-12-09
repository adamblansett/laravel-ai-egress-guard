<?php

declare(strict_types=1);

namespace AdamBlansett\AiEgressGuard;

use AdamBlansett\AiEgressGuard\Console\Commands\BudgetStatusCommand;
use AdamBlansett\AiEgressGuard\Http\AiEgressMiddleware;
use AdamBlansett\AiEgressGuard\Services\AiEgressGuard;
use AdamBlansett\AiEgressGuard\Services\SecretRedactor;
use AdamBlansett\AiEgressGuard\Services\TenantBudgetGuard;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Log\LogManager;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

final class AiEgressGuardServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/ai-egress-guard.php', 'ai-egress-guard');

        $this->app->singleton(SecretRedactor::class, function ($app): SecretRedactor {
            /** @var array<string, mixed> $cfg */
            $cfg = $app['config']->get('ai-egress-guard', []);
            /** @var array<string, string> $patterns */
            $patterns = is_array($cfg['patterns'] ?? null) ? $cfg['patterns'] : [];
            $placeholder = is_string($cfg['placeholder'] ?? null) ? $cfg['placeholder'] : '[REDACTED:{rule}]';
            $validateLuhn = (bool) ($cfg['validate_credit_card_luhn'] ?? true);

            return new SecretRedactor(
                patterns: $patterns,
                placeholder: $placeholder,
                validateCreditCardLuhn: $validateLuhn,
            );
        });

        $this->app->singleton(TenantBudgetGuard::class, function ($app): TenantBudgetGuard {
            /** @var array<string, mixed> $cfg */
            $cfg = $app['config']->get('ai-egress-guard', []);
            /** @var array<string, mixed> $budgetConfig */
            $budgetConfig = is_array($cfg['budget'] ?? null) ? $cfg['budget'] : [];
            /** @var array<string, array{input_per_1m?: float|int, output_per_1m?: float|int}> $pricing */
            $pricing = is_array($cfg['pricing'] ?? null) ? $cfg['pricing'] : [];

            $storeName = isset($budgetConfig['cache_store']) && is_string($budgetConfig['cache_store']) && $budgetConfig['cache_store'] !== ''
                ? $budgetConfig['cache_store']
                : null;

            /** @var CacheFactory $cacheFactory */
            $cacheFactory = $app->make(CacheFactory::class);
            $cacheRepository = $cacheFactory->store($storeName);

            return new TenantBudgetGuard(
                cache: $cacheRepository,
                events: $app->make(Dispatcher::class),
                budgetConfig: $budgetConfig,
                pricing: $pricing,
            );
        });

        $this->app->singleton(AiEgressGuard::class, function ($app): AiEgressGuard {
            /** @var array<string, mixed> $cfg */
            $cfg = $app['config']->get('ai-egress-guard', []);
            $mode = is_string($cfg['mode'] ?? null) ? $cfg['mode'] : AiEgressGuard::MODE_REDACT;
            $channel = isset($cfg['log_channel']) && is_string($cfg['log_channel']) && $cfg['log_channel'] !== ''
                ? $cfg['log_channel']
                : null;

            $logger = null;
            if ($app->bound('log')) {
                $logService = $app->make('log');
                if ($channel !== null && $logService instanceof LogManager) {
                    $logger = $logService->channel($channel);
                } elseif ($logService instanceof LoggerInterface) {
                    $logger = $logService;
                }
            }

            return new AiEgressGuard(
                redactor: $app->make(SecretRedactor::class),
                budgetGuard: $app->make(TenantBudgetGuard::class),
                events: $app->make(Dispatcher::class),
                logger: $logger,
                mode: $mode,
            );
        });

        $this->app->bind(AiEgressMiddleware::class, function ($app): AiEgressMiddleware {
            /** @var array<string, mixed> $cfg */
            $cfg = $app['config']->get('ai-egress-guard', []);
            $defaultTenantId = is_string($cfg['default_tenant_id'] ?? null) && $cfg['default_tenant_id'] !== ''
                ? $cfg['default_tenant_id']
                : 'default';
            $tenantHeader = is_string($cfg['tenant_header'] ?? null) && $cfg['tenant_header'] !== ''
                ? $cfg['tenant_header']
                : 'X-Tenant-ID';

            return new AiEgressMiddleware(
                guard: $app->make(AiEgressGuard::class),
                defaultTenantId: $defaultTenantId,
                tenantHeader: $tenantHeader,
            );
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/ai-egress-guard.php' => config_path('ai-egress-guard.php'),
            ], 'ai-egress-guard-config');

            $this->commands([
                BudgetStatusCommand::class,
            ]);
        }
    }
}
