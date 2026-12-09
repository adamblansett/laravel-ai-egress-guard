<?php

declare(strict_types=1);

namespace AdamBlansett\AiEgressGuard\Facades;

use AdamBlansett\AiEgressGuard\Services\AiEgressGuard;
use AdamBlansett\AiEgressGuard\Support\EgressInspectionResult;
use Illuminate\Support\Facades\Facade;

/**
 * @method static string mode()
 * @method static EgressInspectionResult inspectAndSanitize(string $tenantId, string $model, array<mixed> $payload, ?int $estimatedInputTokens = null)
 *
 * @see AiEgressGuard
 */
final class AiEgress extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return AiEgressGuard::class;
    }
}
