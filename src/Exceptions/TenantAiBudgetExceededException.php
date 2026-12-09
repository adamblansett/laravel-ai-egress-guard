<?php

declare(strict_types=1);

namespace AdamBlansett\AiEgressGuard\Exceptions;

use RuntimeException;

final class TenantAiBudgetExceededException extends RuntimeException
{
    public function __construct(
        public readonly string $tenantId,
        public readonly string $model,
        public readonly string $period,
        public readonly string $metric,
        public readonly float|int $currentUsage,
        public readonly float|int $projectedUsage,
        public readonly float|int $limit,
        string $message = '',
    ) {
        if ($message === '') {
            $message = sprintf(
                'Tenant "%s" exceeded %s %s AI budget on model "%s" (current: %s, projected: %s, limit: %s).',
                $tenantId,
                $period,
                $metric,
                $model,
                (string) $currentUsage,
                (string) $projectedUsage,
                (string) $limit,
            );
        }

        parent::__construct($message);
    }
}
