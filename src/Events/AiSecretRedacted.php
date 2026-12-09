<?php

declare(strict_types=1);

namespace AdamBlansett\AiEgressGuard\Events;

final class AiSecretRedacted
{
    /**
     * @param list<string> $matchedRules
     * @param array<string, int> $ruleCounts
     */
    public function __construct(
        public readonly string $tenantId,
        public readonly string $model,
        public readonly int $redactionCount,
        public readonly array $matchedRules,
        public readonly array $ruleCounts,
    ) {
    }
}
