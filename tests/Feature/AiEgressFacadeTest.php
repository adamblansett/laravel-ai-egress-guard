<?php

declare(strict_types=1);

namespace AdamBlansett\AiEgressGuard\Tests\Feature;

use AdamBlansett\AiEgressGuard\Events\AiEgressBlocked;
use AdamBlansett\AiEgressGuard\Events\AiSecretRedacted;
use AdamBlansett\AiEgressGuard\Exceptions\AiEgressBlockedException;
use AdamBlansett\AiEgressGuard\Facades\AiEgress;
use AdamBlansett\AiEgressGuard\Services\AiEgressGuard;
use AdamBlansett\AiEgressGuard\Services\TenantBudgetGuard;
use AdamBlansett\AiEgressGuard\Tests\TestCase;
use Illuminate\Support\Facades\Event;

final class AiEgressFacadeTest extends TestCase
{
    public function test_facade_resolves_to_ai_egress_guard_and_reports_mode(): void
    {
        $this->assertInstanceOf(AiEgressGuard::class, AiEgress::getFacadeRoot());
        $this->assertSame(AiEgressGuard::MODE_REDACT, AiEgress::mode());
        $this->assertSame(AiEgressGuard::MODE_REDACT, \AiEgress::mode());
    }

    public function test_facade_inspect_and_sanitize_redacts_secrets_and_records_budget(): void
    {
        Event::fake([AiSecretRedacted::class]);

        $result = AiEgress::inspectAndSanitize(
            tenantId: 'tenant-facade',
            model: 'gpt-4o-mini',
            payload: [
                'messages' => [
                    ['role' => 'user', 'content' => 'Contact alice@example.com with sk-proj-1234567890abcdefghijkl'],
                ],
            ],
            estimatedInputTokens: 150,
        );

        $this->assertTrue($result->wasRedacted());
        $this->assertSame(2, $result->redactionCount);
        $this->assertSame(
            'Contact [REDACTED:email] with [REDACTED:openai_key]',
            $result->payload['messages'][0]['content'],
        );

        $usage = $this->app->make(TenantBudgetGuard::class)->getUsage('tenant-facade');
        $this->assertSame(150, $usage['daily_tokens']);
        $this->assertSame(150, $usage['monthly_tokens']);

        Event::assertDispatched(AiSecretRedacted::class);
    }

    public function test_facade_inspect_and_sanitize_respects_block_mode(): void
    {
        Event::fake([AiEgressBlocked::class]);

        $this->app['config']->set('ai-egress-guard.mode', AiEgressGuard::MODE_BLOCK);
        $this->app->forgetInstance(AiEgressGuard::class);
        AiEgress::clearResolvedInstances();

        $this->assertSame(AiEgressGuard::MODE_BLOCK, AiEgress::mode());

        $this->expectException(AiEgressBlockedException::class);

        AiEgress::inspectAndSanitize(
            tenantId: 'tenant-facade-block',
            model: 'gpt-4o',
            payload: [
                'messages' => [
                    ['role' => 'user', 'content' => 'SSN 123-45-6789'],
                ],
            ],
        );
    }
}
