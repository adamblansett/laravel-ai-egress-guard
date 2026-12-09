<?php

declare(strict_types=1);

namespace AdamBlansett\AiEgressGuard\Tests\Feature;

use AdamBlansett\AiEgressGuard\Events\AiEgressBlocked;
use AdamBlansett\AiEgressGuard\Events\AiSecretRedacted;
use AdamBlansett\AiEgressGuard\Events\TenantAiBudgetExceeded;
use AdamBlansett\AiEgressGuard\Exceptions\AiEgressBlockedException;
use AdamBlansett\AiEgressGuard\Exceptions\TenantAiBudgetExceededException;
use AdamBlansett\AiEgressGuard\Http\AiEgressMiddleware;
use AdamBlansett\AiEgressGuard\Services\AiEgressGuard;
use AdamBlansett\AiEgressGuard\Services\TenantBudgetGuard;
use AdamBlansett\AiEgressGuard\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

final class AiEgressMiddlewareTest extends TestCase
{
    public function test_http_with_middleware_sanitizes_json_body_before_hitting_wire(): void
    {
        Event::fake([AiSecretRedacted::class]);

        Http::fake([
            'https://api.openai.com/*' => Http::response(['id' => 'resp_123', 'status' => 'ok'], 200),
        ]);

        $rawStripeKey = 'sk_' . 'live_' . '51AbCdEfGhIjKlMnOpQrStUvWxYz123456';
        $rawSsn = '123-45-6789';

        $response = Http::withMiddleware($this->app->make(AiEgressMiddleware::class))
            ->withHeaders(['X-Tenant-ID' => 'tenant-http'])
            ->post('https://api.openai.com/v1/chat/completions', [
                'model' => 'gpt-4o-mini',
                'messages' => [
                    [
                        'role' => 'user',
                        'content' => "Stripe {$rawStripeKey} and SSN {$rawSsn}",
                    ],
                ],
            ]);

        $this->assertTrue($response->successful());

        Http::assertSent(function (Request $request) use ($rawStripeKey, $rawSsn): bool {
            $body = $request->body();
            $decoded = json_decode($body, true);

            return is_array($decoded)
                && ! str_contains($body, $rawStripeKey)
                && ! str_contains($body, $rawSsn)
                && ($decoded['messages'][0]['content'] ?? '') === 'Stripe [REDACTED:stripe_key] and SSN [REDACTED:ssn]';
        });

        Event::assertDispatched(AiSecretRedacted::class, function (AiSecretRedacted $event): bool {
            return $event->tenantId === 'tenant-http'
                && $event->model === 'gpt-4o-mini'
                && $event->redactionCount === 2;
        });
    }

    public function test_http_with_middleware_aborts_before_wire_in_block_mode(): void
    {
        Event::fake([AiEgressBlocked::class]);
        Http::fake();

        $this->app['config']->set('ai-egress-guard.mode', AiEgressGuard::MODE_BLOCK);
        $this->app->forgetInstance(AiEgressGuard::class);
        $this->app->forgetInstance(AiEgressMiddleware::class);

        try {
            Http::withMiddleware($this->app->make(AiEgressMiddleware::class)->withTenantId('tenant-blocked'))
                ->post('https://api.openai.com/v1/chat/completions', [
                    'model' => 'gpt-4o',
                    'messages' => [
                        ['role' => 'user', 'content' => 'AWS key ' . 'AKIA' . 'IOSFODNN7EXAMPLE'],
                    ],
                ]);
            $this->fail('Expected AiEgressBlockedException before HTTP dispatch.');
        } catch (AiEgressBlockedException $exception) {
            $this->assertSame('tenant-blocked', $exception->tenantId);
            $this->assertSame(['aws_access_key'], $exception->matchedRules);
        }

        Http::assertNothingSent();
        Event::assertDispatched(AiEgressBlocked::class);
    }

    public function test_http_with_middleware_aborts_before_wire_when_tenant_budget_exceeded(): void
    {
        Event::fake([TenantAiBudgetExceeded::class]);
        Http::fake();

        $this->app['config']->set('ai-egress-guard.budget.default_daily_token_limit', 10);
        $this->app->forgetInstance(TenantBudgetGuard::class);
        $this->app->forgetInstance(AiEgressGuard::class);
        $this->app->forgetInstance(AiEgressMiddleware::class);

        $middleware = $this->app->make(AiEgressMiddleware::class)
            ->withTenantResolver(fn (): string => 'tenant-resolver-id');

        try {
            Http::withMiddleware($middleware)
                ->post('https://api.openai.com/v1/chat/completions', [
                    'model' => 'gpt-4o',
                    'messages' => [
                        ['role' => 'user', 'content' => str_repeat('token-heavy-prompt ', 20)],
                    ],
                ]);
            $this->fail('Expected TenantAiBudgetExceededException.');
        } catch (TenantAiBudgetExceededException $exception) {
            $this->assertSame('tenant-resolver-id', $exception->tenantId);
            $this->assertSame('daily', $exception->period);
            $this->assertSame('tokens', $exception->metric);
        }

        Http::assertNothingSent();
        Event::assertDispatched(TenantAiBudgetExceeded::class);
    }

    public function test_http_with_middleware_passes_through_non_json_form_requests(): void
    {
        Http::fake([
            'https://api.example.com/*' => Http::response('ok', 200),
        ]);

        $response = Http::withMiddleware($this->app->make(AiEgressMiddleware::class))
            ->asForm()
            ->post('https://api.example.com/webhook', [
                'status' => 'healthy',
            ]);

        $this->assertTrue($response->successful());
        Http::assertSentCount(1);
    }
}
