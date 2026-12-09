<?php

declare(strict_types=1);

namespace AdamBlansett\AiEgressGuard\Events;

final class TenantAiBudgetExceeded
{
    public function __construct(
        public readonly string $tenantId,
        public readonly string $model,
        public readonly string $period,
        public readonly string $metric,
        public readonly float|int $currentUsage,
        public readonly float|int $projectedUsage,
        public readonly float|int $limit,
    ) {
    }
}
