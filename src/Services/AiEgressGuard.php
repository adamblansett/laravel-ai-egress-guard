<?php

declare(strict_types=1);

namespace AdamBlansett\AiEgressGuard\Services;

use AdamBlansett\AiEgressGuard\Events\AiEgressBlocked;
use AdamBlansett\AiEgressGuard\Events\AiSecretRedacted;
use AdamBlansett\AiEgressGuard\Exceptions\AiEgressBlockedException;
use AdamBlansett\AiEgressGuard\Exceptions\TenantAiBudgetExceededException;
use AdamBlansett\AiEgressGuard\Support\EgressInspectionResult;
use Illuminate\Contracts\Events\Dispatcher;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;

final class AiEgressGuard
{
    public const MODE_REDACT = 'redact';
    public const MODE_BLOCK = 'block';

    private string $mode;

    public function __construct(
        private readonly SecretRedactor $redactor,
        private readonly TenantBudgetGuard $budgetGuard,
        private readonly Dispatcher $events,
        private readonly ?LoggerInterface $logger = null,
        string $mode = self::MODE_REDACT,
    ) {
        if (! in_array($mode, [self::MODE_REDACT, self::MODE_BLOCK], true)) {
            throw new InvalidArgumentException(sprintf('Invalid ai-egress-guard mode "%s". Expected "redact" or "block".', $mode));
        }

        $this->mode = $mode;
    }

    public function mode(): string
    {
        return $this->mode;
    }

    /**
     * @param array<mixed> $payload
     */
    public function inspectAndSanitize(
        string $tenantId,
        string $model,
        array $payload,
        ?int $estimatedInputTokens = null,
    ): EgressInspectionResult {
        $redaction = $this->redactor->redactPayload($payload);

        if ($redaction->hasRedactions()) {
            if ($this->mode === self::MODE_BLOCK) {
                $this->logMetadata('warning', 'AI egress blocked due to sensitive payload detection.', [
                    'tenant_id' => $tenantId,
                    'model' => $model,
                    'mode' => $this->mode,
                    'reason' => 'sensitive_data_detected',
                    'redaction_count' => $redaction->redactionCount,
                    'matched_rules' => $redaction->matchedRules,
                    'rule_counts' => $redaction->ruleCounts,
                ]);

                $this->events->dispatch(new AiEgressBlocked(
                    tenantId: $tenantId,
                    model: $model,
                    reason: 'sensitive_data_detected',
                    matchedRules: $redaction->matchedRules,
                    redactionCount: $redaction->redactionCount,
                ));

                throw new AiEgressBlockedException(
                    tenantId: $tenantId,
                    model: $model,
                    reason: 'sensitive_data_detected',
                    matchedRules: $redaction->matchedRules,
                    redactionCount: $redaction->redactionCount,
                );
            }

            $this->logMetadata('notice', 'AI egress payload sanitized prior to dispatch.', [
                'tenant_id' => $tenantId,
                'model' => $model,
                'mode' => $this->mode,
                'redaction_count' => $redaction->redactionCount,
                'matched_rules' => $redaction->matchedRules,
                'rule_counts' => $redaction->ruleCounts,
            ]);

            $this->events->dispatch(new AiSecretRedacted(
                tenantId: $tenantId,
                model: $model,
                redactionCount: $redaction->redactionCount,
                matchedRules: $redaction->matchedRules,
                ruleCounts: $redaction->ruleCounts,
            ));
        }

        /** @var array<mixed> $sanitizedPayload */
        $sanitizedPayload = is_array($redaction->value) ? $redaction->value : $payload;
        $estimatedTokens = $this->budgetGuard->estimateTokens($sanitizedPayload, $estimatedInputTokens);
        $estimatedCostUsd = $this->budgetGuard->estimateCostUsd($model, $estimatedTokens);

        try {
            $this->budgetGuard->checkAndRecord(
                tenantId: $tenantId,
                model: $model,
                inputTokens: $estimatedTokens,
                outputTokens: 0,
                costUsd: $estimatedCostUsd,
            );
        } catch (TenantAiBudgetExceededException $exception) {
            $this->logMetadata('warning', 'AI egress blocked due to tenant budget limit.', [
                'tenant_id' => $tenantId,
                'model' => $model,
                'mode' => $this->mode,
                'period' => $exception->period,
                'metric' => $exception->metric,
                'current_usage' => $exception->currentUsage,
                'projected_usage' => $exception->projectedUsage,
                'limit' => $exception->limit,
            ]);

            throw $exception;
        }

        return new EgressInspectionResult(
            payload: $sanitizedPayload,
            redactionCount: $redaction->redactionCount,
            matchedRules: $redaction->matchedRules,
            ruleCounts: $redaction->ruleCounts,
            estimatedTokens: $estimatedTokens,
            estimatedCostUsd: $estimatedCostUsd,
            mode: $this->mode,
        );
    }

    /**
     * @param array<string, mixed> $context
     */
    private function logMetadata(string $level, string $message, array $context): void
    {
        $this->logger?->log($level, $message, $context);
    }
}
