<?php

declare(strict_types=1);

namespace AdamBlansett\AiEgressGuard\Events;

final class AiEgressBlocked
{
    /**
     * @param list<string> $matchedRules
     */
    public function __construct(
        public readonly string $tenantId,
        public readonly string $model,
        public readonly string $reason,
        public readonly array $matchedRules,
        public readonly int $redactionCount,
    ) {
    }
}
