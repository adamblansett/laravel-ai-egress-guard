<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Enforcement Mode
    |--------------------------------------------------------------------------
    |
    | Supported modes:
    | - "redact": Replace detected secrets/PII with placeholders before sending.
    | - "block":  Abort the outbound AI request and throw AiEgressBlockedException.
    |
    */
    'mode' => env('AI_EGRESS_GUARD_MODE', 'redact'),

    /*
    |--------------------------------------------------------------------------
    | Redaction Placeholder Template
    |--------------------------------------------------------------------------
    |
    | "{rule}" is replaced with the matched pattern rule name.
    |
    */
    'placeholder' => '[REDACTED:{rule}]',

    /*
    |--------------------------------------------------------------------------
    | Validate Credit Cards with Luhn Check
    |--------------------------------------------------------------------------
    */
    'validate_credit_card_luhn' => true,

    /*
    |--------------------------------------------------------------------------
    | Secret & PII Detection Patterns
    |--------------------------------------------------------------------------
    |
    | Ordered map of rule name => PCRE regular expression.
    |
    */
    'patterns' => [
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
    ],

    /*
    |--------------------------------------------------------------------------
    | Tenant Budget Caps
    |--------------------------------------------------------------------------
    */
    'budget' => [
        'enabled' => true,
        'cache_store' => env('AI_EGRESS_GUARD_CACHE_STORE', null),
        'cache_prefix' => 'ai_egress_guard',
        'default_daily_token_limit' => 250_000,
        'default_monthly_token_limit' => 5_000_000,
        'default_daily_usd_limit' => 25.0,
        'default_monthly_usd_limit' => 500.0,
        'tenants' => [
            // 'tenant-123' => [
            //     'daily_token_limit' => 50_000,
            //     'monthly_token_limit' => 1_000_000,
            //     'daily_usd_limit' => 5.0,
            //     'monthly_usd_limit' => 100.0,
            // ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Model Pricing Table (USD per 1,000,000 tokens)
    |--------------------------------------------------------------------------
    */
    'pricing' => [
        'gpt-4o' => [
            'input_per_1m' => 2.50,
            'output_per_1m' => 10.00,
        ],
        'gpt-4o-mini' => [
            'input_per_1m' => 0.15,
            'output_per_1m' => 0.60,
        ],
        'claude-3-5-sonnet' => [
            'input_per_1m' => 3.00,
            'output_per_1m' => 15.00,
        ],
        'claude-sonnet-4-20250514' => [
            'input_per_1m' => 3.00,
            'output_per_1m' => 15.00,
        ],
        'gemini-2.5-flash' => [
            'input_per_1m' => 0.15,
            'output_per_1m' => 0.60,
        ],
        'default' => [
            'input_per_1m' => 1.00,
            'output_per_1m' => 4.00,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Logging & HTTP Middleware Defaults
    |--------------------------------------------------------------------------
    */
    'log_channel' => env('AI_EGRESS_GUARD_LOG_CHANNEL', null),
    'default_tenant_id' => 'default',
    'tenant_header' => 'X-Tenant-ID',
];
