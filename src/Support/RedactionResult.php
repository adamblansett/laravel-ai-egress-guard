<?php

declare(strict_types=1);

namespace AdamBlansett\AiEgressGuard\Support;

final class RedactionResult
{
    /**
     * @param list<string> $matchedRules
     * @param array<string, int> $ruleCounts
     */
    public function __construct(
        public readonly mixed $value,
        public readonly int $redactionCount,
        public readonly array $matchedRules,
        public readonly array $ruleCounts,
    ) {
    }

    public function hasRedactions(): bool
    {
        return $this->redactionCount > 0;
    }
}
