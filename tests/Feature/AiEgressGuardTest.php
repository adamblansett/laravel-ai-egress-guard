<?php

declare(strict_types=1);

namespace AdamBlansett\AiEgressGuard\Tests\Feature;

use AdamBlansett\AiEgressGuard\Events\AiEgressBlocked;
use AdamBlansett\AiEgressGuard\Events\AiSecretRedacted;
use AdamBlansett\AiEgressGuard\Events\TenantAiBudgetExceeded;
use AdamBlansett\AiEgressGuard\Exceptions\AiEgressBlockedException;
use AdamBlansett\AiEgressGuard\Exceptions\TenantAiBudgetExceededException;
use AdamBlansett\AiEgressGuard\Services\AiEgressGuard;
use AdamBlansett\AiEgressGuard\Services\SecretRedactor;
use AdamBlansett\AiEgressGuard\Services\TenantBudgetGuard;
use AdamBlansett\AiEgressGuard\Tests\TestCase;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Event;
use Psr\Log\AbstractLogger;
use Stringable;

final class AiEgressGuardTest extends TestCase
{
    public function test_redact_mode_sanitizes_payload_dispatches_event_and_logs_metadata_without_raw_secrets(): void
    {
        Event::fake([AiSecretRedacted::class, AiEgressBlocked::class]);

        $spyLogger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [
                    'level' => $level,
                    'message' => (string) $message,
                    'context' => $context,
                ];
            }
        };

        $guard = new AiEgressGuard(
            redactor: $this->app->make(SecretRedactor::class),
            budgetGuard: $this->app->make(TenantBudgetGuard::class),
            events: $this->app->make(Dispatcher::class),
            logger: $spyLogger,
            mode: AiEgressGuard::MODE_REDACT,
        );

        $rawSecret = 'sk-' . 'proj-supersecretvalue1234567890abcd';
        $rawEmail = 'founder@secret-startup.io';

        $result = $guard->inspectAndSanitize(
            tenantId: 'tenant-1',
            model: 'gpt-4o',
            payload: [
                'model' => 'gpt-4o',
                'messages' => [
                    ['role' => 'user', 'content' => "Key {$rawSecret} for {$rawEmail}"],
                ],
            ],
            estimatedInputTokens: 120,
        );

        $this->assertTrue($result->wasRedacted());
        $this->assertSame(2, $result->redactionCount);
        $this->assertEqualsCanonicalizing(['openai_key', 'email'], $result->matchedRules);
        $this->assertSame('Key [REDACTED:openai_key] for [REDACTED:email]', $result->payload['messages'][0]['content']);
        $this->assertSame(120, $result->estimatedTokens);

        Event::assertDispatched(AiSecretRedacted::class, function (AiSecretRedacted $event): bool {
            return $event->tenantId === 'tenant-1'
                && $event->model === 'gpt-4o'
                && $event->redactionCount === 2
                && $event->ruleCounts === ['openai_key' => 1, 'email' => 1];
        });
        Event::assertNotDispatched(AiEgressBlocked::class);

        $this->assertCount(1, $spyLogger->records);
        $serializedLog = (string) json_encode($spyLogger->records[0]);
        $this->assertStringNotContainsString($rawSecret, $serializedLog);
        $this->assertStringNotContainsString($rawEmail, $serializedLog);
        $this->assertStringContainsString('openai_key', $serializedLog);
        $this->assertStringContainsString('tenant-1', $serializedLog);
    }

    public function test_block_mode_throws_exception_dispatches_ai_egress_blocked_and_skips_budget_recording(): void
    {
        Event::fake([AiEgressBlocked::class, AiSecretRedacted::class]);

        $this->app['config']->set('ai-egress-guard.mode', AiEgressGuard::MODE_BLOCK);
        $this->app->forgetInstance(AiEgressGuard::class);

        $guard = $this->app->make(AiEgressGuard::class);
        $budgetGuard = $this->app->make(TenantBudgetGuard::class);

        try {
            $guard->inspectAndSanitize(
                tenantId: 'tenant-strict',
                model: 'claude-3-5-sonnet',
                payload: [
                    'messages' => [
                        ['role' => 'user', 'content' => 'Use ' . 'sk-' . 'ant-api03-abcdefghijklmnopqrstuvwx'],
                    ],
                ],
                estimatedInputTokens: 500,
            );
            $this->fail('Expected AiEgressBlockedException in block mode.');
        } catch (AiEgressBlockedException $exception) {
            $this->assertSame('tenant-strict', $exception->tenantId);
            $this->assertSame('claude-3-5-sonnet', $exception->model);
            $this->assertSame(['anthropic_key'], $exception->matchedRules);
            $this->assertSame(1, $exception->redactionCount);
        }

        Event::assertDispatched(AiEgressBlocked::class, function (AiEgressBlocked $event): bool {
            return $event->tenantId === 'tenant-strict'
                && $event->matchedRules === ['anthropic_key']
                && $event->redactionCount === 1;
        });
        Event::assertNotDispatched(AiSecretRedacted::class);

        $usage = $budgetGuard->getUsage('tenant-strict');
        $this->assertSame(0, $usage['daily_tokens']);
    }

    public function test_clean_payload_passes_without_dispatching_redaction_or_block_events(): void
    {
        Event::fake([AiSecretRedacted::class, AiEgressBlocked::class, TenantAiBudgetExceeded::class]);

        $guard = $this->app->make(AiEgressGuard::class);
        $result = $guard->inspectAndSanitize(
            tenantId: 'tenant-clean',
            model: 'gpt-4o-mini',
            payload: [
                'model' => 'gpt-4o-mini',
                'messages' => [
                    ['role' => 'user', 'content' => 'Summarize quarterly revenue trends.'],
                ],
            ],
        );

        $this->assertFalse($result->wasRedacted());
        $this->assertSame(0, $result->redactionCount);
        $this->assertGreaterThan(0, $result->estimatedTokens);

        Event::assertNotDispatched(AiSecretRedacted::class);
        Event::assertNotDispatched(AiEgressBlocked::class);
        Event::assertNotDispatched(TenantAiBudgetExceeded::class);
    }

    public function test_inspect_and_sanitize_enforces_tenant_budget_caps(): void
    {
        Event::fake([TenantAiBudgetExceeded::class]);

        $this->app['config']->set('ai-egress-guard.budget.default_daily_token_limit', 100);
        $this->app->forgetInstance(TenantBudgetGuard::class);
        $this->app->forgetInstance(AiEgressGuard::class);

        $guard = $this->app->make(AiEgressGuard::class);

        $guard->inspectAndSanitize('tenant-cap', 'gpt-4o-mini', ['prompt' => 'hello'], 60);

        $this->expectException(TenantAiBudgetExceededException::class);
        $guard->inspectAndSanitize('tenant-cap', 'gpt-4o-mini', ['prompt' => 'world'], 50);
    }
}
