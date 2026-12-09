<?php

declare(strict_types=1);

namespace AdamBlansett\AiEgressGuard\Http;

use AdamBlansett\AiEgressGuard\Services\AiEgressGuard;
use Closure;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;

final class AiEgressMiddleware
{
    public function __construct(
        private readonly AiEgressGuard $guard,
        private readonly string $defaultTenantId = 'default',
        private readonly string $tenantHeader = 'X-Tenant-ID',
        private readonly ?Closure $tenantResolver = null,
    ) {
    }

    public function withTenantId(string $tenantId): self
    {
        return new self(
            guard: $this->guard,
            defaultTenantId: $tenantId,
            tenantHeader: $this->tenantHeader,
            tenantResolver: $this->tenantResolver,
        );
    }

    /**
     * @param Closure(RequestInterface, array<string, mixed>): (?string) $resolver
     */
    public function withTenantResolver(Closure $resolver): self
    {
        return new self(
            guard: $this->guard,
            defaultTenantId: $this->defaultTenantId,
            tenantHeader: $this->tenantHeader,
            tenantResolver: $resolver,
        );
    }

    /**
     * Guzzle / Laravel Http::withMiddleware() compatible middleware factory.
     */
    public function __invoke(callable $handler): callable
    {
        return function (RequestInterface $request, array $options) use ($handler) {
            $contentType = strtolower($request->getHeaderLine('Content-Type'));
            if ($contentType !== '' && ! str_contains($contentType, 'json')) {
                return $handler($request, $options);
            }

            $body = $request->getBody();
            $rawBody = (string) $body;
            if ($body->isSeekable()) {
                $body->rewind();
            }

            if (trim($rawBody) === '') {
                return $handler($request, $options);
            }

            $decoded = json_decode($rawBody, true);
            if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
                return $handler($request, $options);
            }

            $tenantId = $this->resolveTenantId($request, $options);
            $model = $this->resolveModel($decoded, $options);
            $estimatedTokens = isset($options['ai_egress_tokens']) && is_int($options['ai_egress_tokens'])
                ? $options['ai_egress_tokens']
                : null;

            $result = $this->guard->inspectAndSanitize(
                tenantId: $tenantId,
                model: $model,
                payload: $decoded,
                estimatedInputTokens: $estimatedTokens,
            );

            $encoded = json_encode(
                $result->payload,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );

            $request = $request
                ->withoutHeader('Content-Length')
                ->withBody(Utils::streamFor($encoded));

            return $handler($request, $options);
        };
    }

    /**
     * @param array<string, mixed> $options
     */
    private function resolveTenantId(RequestInterface $request, array $options): string
    {
        if ($this->tenantResolver !== null) {
            $resolved = ($this->tenantResolver)($request, $options);
            if (is_string($resolved) && $resolved !== '') {
                return $resolved;
            }
        }

        if (isset($options['ai_egress_tenant_id']) && is_string($options['ai_egress_tenant_id']) && $options['ai_egress_tenant_id'] !== '') {
            return $options['ai_egress_tenant_id'];
        }

        $headerValue = trim($request->getHeaderLine($this->tenantHeader));
        if ($headerValue !== '') {
            return $headerValue;
        }

        return $this->defaultTenantId;
    }

    /**
     * @param array<mixed> $payload
     * @param array<string, mixed> $options
     */
    private function resolveModel(array $payload, array $options): string
    {
        if (isset($options['ai_egress_model']) && is_string($options['ai_egress_model']) && $options['ai_egress_model'] !== '') {
            return $options['ai_egress_model'];
        }

        if (isset($payload['model']) && is_string($payload['model']) && $payload['model'] !== '') {
            return $payload['model'];
        }

        return 'default';
    }
}
