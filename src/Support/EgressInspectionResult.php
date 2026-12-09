<?php

declare(strict_types=1);

namespace AdamBlansett\AiEgressGuard\Support;

final class EgressInspectionResult
{
    /**
     * @param array<mixed> $payload
     * @param list<string> $matchedRules
     * @param array<string, int> $ruleCounts
     */
    public function __construct(
        public readonly array $payload,
        public readonly int $redactionCount,
        public readonly array $matchedRules,
        public readonly array $ruleCounts,
        public readonly int $estimatedTokens,
        public readonly float $estimatedCostUsd,
        public readonly string $mode,
    ) {
    }

    public function wasRedacted(): bool
    {
        return $this->redactionCount > 0;
    }
}
