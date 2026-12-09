<?php

declare(strict_types=1);

namespace AdamBlansett\AiEgressGuard\Exceptions;

use RuntimeException;

final class AiEgressBlockedException extends RuntimeException
{
    /**
     * @param list<string> $matchedRules
     */
    public function __construct(
        public readonly string $tenantId,
        public readonly string $model,
        public readonly string $reason,
        public readonly array $matchedRules = [],
        public readonly int $redactionCount = 0,
        string $message = '',
    ) {
        if ($message === '') {
            $rules = $matchedRules === [] ? 'none' : implode(', ', $matchedRules);
            $message = sprintf(
                'AI egress blocked for tenant "%s" on model "%s" (%s; matched rules: %s).',
                $tenantId,
                $model,
                $reason,
                $rules,
            );
        }

        parent::__construct($message);
    }
}
