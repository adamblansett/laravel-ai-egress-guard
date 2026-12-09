<?php

declare(strict_types=1);

namespace AdamBlansett\AiEgressGuard\Services;

use AdamBlansett\AiEgressGuard\Support\RedactionResult;
use JsonException;
use JsonSerializable;

final class SecretRedactor
{
    /** @var array<string, string> */
    private array $patterns;

    private string $placeholder;

    private bool $validateCreditCardLuhn;

    /**
     * @param array<string, string> $patterns
     */
    public function __construct(
        array $patterns = [],
        string $placeholder = '[REDACTED:{rule}]',
        bool $validateCreditCardLuhn = true,
    ) {
        $this->patterns = $patterns !== [] ? $patterns : self::defaultPatterns();
        $this->placeholder = $placeholder;
        $this->validateCreditCardLuhn = $validateCreditCardLuhn;
    }

    /**
     * @return array<string, string>
     */
    public static function defaultPatterns(): array
    {
        return [
            'pem_private_key' => '/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----[\s\S]*?-----END [A-Z0-9 ]*PRIVATE KEY-----/',
            'anthropic_key' => '/\bsk-ant-[A-Za-z0-9_-]{20,}\b/',
            'openai_key' => '/\bsk-(?!ant-)(?:proj-|svcacct-)?[A-Za-z0-9_-]{20,}\b/',
            'stripe_key' => '/\bsk_(?:live|test)_[A-Za-z0-9]{16,}\b/',
            'github_token' => '/\b(?:ghp|gho|ghu|ghs|ghr)_[A-Za-z0-9]{20,}\b/',
            'aws_access_key' => '/\b(?:AKIA|ASIA)[0-9A-Z]{16}\b/',
            'bearer_token' => '/\bBearer\s+[A-Za-z0-9\-._~+\/]+=*\b/i',
            'ssn' => '/\b(?!000|666|9\d{2})\d{3}-(?!00)\d{2}-(?!0000)\d{4}\b/',
            'credit_card' => '/\b\d(?:[ -]*\d){12,18}\b/',
            'email' => '/\b[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}\b/',
        ];
    }

    public function redactString(string $input): RedactionResult
    {
        if ($input === '') {
            return new RedactionResult('', 0, [], []);
        }

        $text = $input;
        $totalCount = 0;
        /** @var array<string, int> $ruleCounts */
        $ruleCounts = [];

        foreach ($this->patterns as $rule => $pattern) {
            if (! is_string($pattern) || $pattern === '') {
                continue;
            }

            $replacement = $this->formatPlaceholder((string) $rule);
            $matchedForRule = 0;

            $updated = preg_replace_callback(
                $pattern,
                function (array $matches) use ($rule, $replacement, &$matchedForRule): string {
                    $match = $matches[0];

                    if ($rule === 'credit_card' && $this->validateCreditCardLuhn && ! self::passesLuhn($match)) {
                        return $match;
                    }

                    $matchedForRule++;

                    return $replacement;
                },
                $text,
            );

            if ($updated !== null && $matchedForRule > 0) {
                $text = $updated;
                $totalCount += $matchedForRule;
                $ruleCounts[(string) $rule] = ($ruleCounts[(string) $rule] ?? 0) + $matchedForRule;
            }
        }

        return new RedactionResult(
            value: $text,
            redactionCount: $totalCount,
            matchedRules: array_keys($ruleCounts),
            ruleCounts: $ruleCounts,
        );
    }

    /**
     * @param array<mixed> $payload
     */
    public function redactPayload(array $payload): RedactionResult
    {
        /** @var array<string, int> $ruleCounts */
        $ruleCounts = [];
        $totalCount = 0;

        $sanitized = $this->walkValue($payload, $totalCount, $ruleCounts);

        return new RedactionResult(
            value: $sanitized,
            redactionCount: $totalCount,
            matchedRules: array_keys($ruleCounts),
            ruleCounts: $ruleCounts,
        );
    }

    public function redactJson(string $json): RedactionResult
    {
        if ($json === '') {
            return new RedactionResult('', 0, [], []);
        }

        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->redactString($json);
        }

        if (! is_array($decoded)) {
            if (is_string($decoded)) {
                $result = $this->redactString($decoded);
                $encoded = json_encode($result->value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

                return new RedactionResult(
                    value: $encoded === false ? $json : $encoded,
                    redactionCount: $result->redactionCount,
                    matchedRules: $result->matchedRules,
                    ruleCounts: $result->ruleCounts,
                );
            }

            return new RedactionResult($json, 0, [], []);
        }

        $result = $this->redactPayload($decoded);
        $encoded = json_encode($result->value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return new RedactionResult(
            value: $encoded === false ? $json : $encoded,
            redactionCount: $result->redactionCount,
            matchedRules: $result->matchedRules,
            ruleCounts: $result->ruleCounts,
        );
    }

    public static function passesLuhn(string $candidate): bool
    {
        $digits = preg_replace('/\D+/', '', $candidate);
        if (! is_string($digits)) {
            return false;
        }

        $length = strlen($digits);
        if ($length < 13 || $length > 19 || preg_match('/^0+$/', $digits) === 1) {
            return false;
        }

        $sum = 0;
        $shouldDouble = false;

        for ($i = $length - 1; $i >= 0; $i--) {
            $digit = (int) $digits[$i];

            if ($shouldDouble) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }

            $sum += $digit;
            $shouldDouble = ! $shouldDouble;
        }

        return ($sum % 10) === 0;
    }

    /**
     * @param array<string, int> $ruleCounts
     */
    private function walkValue(mixed $value, int &$totalCount, array &$ruleCounts): mixed
    {
        if (is_string($value)) {
            $result = $this->redactString($value);
            if ($result->redactionCount > 0) {
                $totalCount += $result->redactionCount;
                foreach ($result->ruleCounts as $rule => $count) {
                    $ruleCounts[$rule] = ($ruleCounts[$rule] ?? 0) + $count;
                }
            }

            return $result->value;
        }

        if (is_array($value)) {
            $sanitized = [];
            foreach ($value as $key => $item) {
                $sanitized[$key] = $this->walkValue($item, $totalCount, $ruleCounts);
            }

            return $sanitized;
        }

        if ($value instanceof JsonSerializable) {
            return $this->walkValue($value->jsonSerialize(), $totalCount, $ruleCounts);
        }

        if (is_object($value)) {
            $vars = get_object_vars($value);

            return $this->walkValue($vars, $totalCount, $ruleCounts);
        }

        return $value;
    }

    private function formatPlaceholder(string $rule): string
    {
        return str_replace('{rule}', $rule, $this->placeholder);
    }
}
