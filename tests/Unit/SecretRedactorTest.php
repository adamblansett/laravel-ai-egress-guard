<?php

declare(strict_types=1);

namespace AdamBlansett\AiEgressGuard\Tests\Unit;

use AdamBlansett\AiEgressGuard\Services\SecretRedactor;
use AdamBlansett\AiEgressGuard\Tests\TestCase;

final class SecretRedactorTest extends TestCase
{
    public function test_it_redacts_all_supported_secret_and_pii_patterns(): void
    {
        $redactor = $this->app->make(SecretRedactor::class);

        $pemKey = "-----BEGIN RSA PRIVATE KEY-----\nMIIBOgIBAAJBALeFakeKeyMaterial1234567890\n-----END RSA PRIVATE KEY-----";
        $openAiKey = 'sk-' . 'proj-1234567890abcdefghijklmnopqrstuvwxyz';
        $anthropicKey = 'sk-' . 'ant-api03-abcdefghijklmnopqrstuvwxyz123456';
        $stripeKey = 'sk_' . 'live_' . '51AbCdEfGhIjKlMnOpQrStUvWxYz123456';
        $githubToken = 'ghp_' . '1234567890abcdefghijklmnopqrstuvwxyz';
        $awsKey = 'AKIA' . 'IOSFODNN7EXAMPLE';
        $bearer = 'Bearer eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.payload.sig';
        $ssn = '123-45-6789';
        $email = 'alice.dev@example.com';

        $input = implode("\n", [
            "Contact: {$email}",
            "SSN: {$ssn}",
            "AWS: {$awsKey}",
            "OpenAI: {$openAiKey}",
            "Anthropic: {$anthropicKey}",
            "Stripe: {$stripeKey}",
            "GitHub: {$githubToken}",
            "Auth: {$bearer}",
            "PEM: {$pemKey}",
        ]);

        $result = $redactor->redactString($input);

        $this->assertTrue($result->hasRedactions());
        $this->assertSame(9, $result->redactionCount);
        $this->assertEqualsCanonicalizing([
            'pem_private_key',
            'anthropic_key',
            'openai_key',
            'stripe_key',
            'github_token',
            'aws_access_key',
            'bearer_token',
            'ssn',
            'email',
        ], $result->matchedRules);

        foreach ([$pemKey, $openAiKey, $anthropicKey, $stripeKey, $githubToken, $awsKey, 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9', $ssn, $email] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $result->value);
        }

        $this->assertStringContainsString('[REDACTED:anthropic_key]', (string) $result->value);
        $this->assertStringContainsString('[REDACTED:openai_key]', (string) $result->value);
        $this->assertStringContainsString('[REDACTED:stripe_key]', (string) $result->value);
        $this->assertStringContainsString('[REDACTED:github_token]', (string) $result->value);
        $this->assertStringContainsString('[REDACTED:aws_access_key]', (string) $result->value);
        $this->assertStringContainsString('[REDACTED:bearer_token]', (string) $result->value);
        $this->assertStringContainsString('[REDACTED:pem_private_key]', (string) $result->value);
        $this->assertStringContainsString('[REDACTED:ssn]', (string) $result->value);
        $this->assertStringContainsString('[REDACTED:email]', (string) $result->value);
    }

    public function test_it_validates_credit_cards_with_luhn_and_leaves_non_luhn_numbers_intact(): void
    {
        $redactor = $this->app->make(SecretRedactor::class);

        $validVisa = '4111-1111-1111-1111';
        $invalidCard = '4111-1111-1111-1112';
        $orderNumber = '1234567890123457'; // fails Luhn

        $this->assertTrue(SecretRedactor::passesLuhn($validVisa));
        $this->assertFalse(SecretRedactor::passesLuhn($invalidCard));
        $this->assertFalse(SecretRedactor::passesLuhn($orderNumber));

        $result = $redactor->redactString("Card {$validVisa}, ref {$invalidCard}, order {$orderNumber}");

        $this->assertSame(1, $result->redactionCount);
        $this->assertSame(['credit_card'], $result->matchedRules);
        $this->assertStringNotContainsString($validVisa, (string) $result->value);
        $this->assertStringContainsString('[REDACTED:credit_card]', (string) $result->value);
        $this->assertStringContainsString($invalidCard, (string) $result->value);
        $this->assertStringContainsString($orderNumber, (string) $result->value);
    }

    public function test_it_recursively_redacts_nested_arrays_and_json_strings(): void
    {
        $redactor = $this->app->make(SecretRedactor::class);

        $payload = [
            'model' => 'gpt-4o-mini',
            'messages' => [
                ['role' => 'system', 'content' => 'Never leak ' . 'ghp_' . '1234567890abcdefghijklmnopqrstuvwxyz'],
                [
                    'role' => 'user',
                    'content' => 'My email is bob@company.org and card is 4242 4242 4242 4242',
                    'metadata' => [
                        'nested' => [
                            'aws' => 'AKIA' . 'IOSFODNN7EXAMPLE',
                            'safe_count' => 42,
                        ],
                    ],
                ],
            ],
        ];

        $result = $redactor->redactPayload($payload);

        $this->assertSame(4, $result->redactionCount);
        $this->assertEqualsCanonicalizing(['github_token', 'email', 'credit_card', 'aws_access_key'], $result->matchedRules);

        /** @var array<mixed> $sanitized */
        $sanitized = $result->value;
        $this->assertSame('Never leak [REDACTED:github_token]', $sanitized['messages'][0]['content']);
        $this->assertSame('My email is [REDACTED:email] and card is [REDACTED:credit_card]', $sanitized['messages'][1]['content']);
        $this->assertSame('[REDACTED:aws_access_key]', $sanitized['messages'][1]['metadata']['nested']['aws']);
        $this->assertSame(42, $sanitized['messages'][1]['metadata']['nested']['safe_count']);

        $jsonInput = (string) json_encode($payload);
        $jsonResult = $redactor->redactJson($jsonInput);
        $this->assertSame(4, $jsonResult->redactionCount);
        $this->assertStringNotContainsString('4242 4242 4242 4242', (string) $jsonResult->value);
        $this->assertStringNotContainsString('bob@company.org', (string) $jsonResult->value);
    }
}
