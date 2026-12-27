<?php

$installUrl = env('DISCOVER_AGENT_INSTALL_URL', 'https://github.com/LarssenConsulting/StackCard/releases/latest/download/install.sh');

return [

    // Script that installs the agent (agent/packaging/install.sh), shown with each enrollment token.
    'agent_install_url' => $installUrl,

    // Latest agent version (one line, published next to install.sh), to flag outdated agents.
    // Empty: no check.
    'agent_version_url' => env('DISCOVER_AGENT_VERSION_URL', dirname($installUrl).'/version.txt'),

    // Reverse proxies in front of the central (Traefik...), comma-separated addresses or ranges.
    // Empty: the address of the connection is the caller's. Never `*`: see App\Support\TrustedProxyList.
    'trusted_proxies' => env('DISCOVER_TRUSTED_PROXIES', ''),

    // Docker images: hours between two checks of a tag on its registry (0: never ask a registry), and the
    // registries the central may ask. Image names come from agents: any other host is never contacted.
    // AI review of the Apache configuration. Driver: `cli` (claude -p, the machine's Claude login: development,
    // staging), `api` (Messages API with ANTHROPIC_API_KEY: production) or `off`. Model benchmarked on 2026-12-28:
    // see docs/superpowers/specs/2026-12-28-apache-config-review-design.md.
    'ai' => [
        'driver' => env('DISCOVER_AI_DRIVER', 'off'),
        'model' => env('DISCOVER_AI_MODEL', 'claude-sonnet-5-5'),
        'effort' => env('DISCOVER_AI_EFFORT', 'medium'),
        'api_key' => env('ANTHROPIC_API_KEY'),
        'claude_bin' => env('DISCOVER_AI_CLAUDE_BIN', 'claude'),
        'max_budget_usd' => (float) env('DISCOVER_AI_MAX_BUDGET_USD', 2),
        'timeout' => (int) env('DISCOVER_AI_TIMEOUT', 600),
        // List prices, USD per million tokens [input, output], for the cost shown with each review (api driver).
        'prices' => [
            'claude-sonnet-5-5' => [2.0, 10.0],
            'claude-opus-5-5' => [4.0, 20.0],
            'claude-haiku-5-5' => [0.10, 0.50],
            'claude-fable-5-2' => [8.0, 40.0],
        ],
    ],

    'image_check_hours' => (int) env('DISCOVER_IMAGE_CHECK_HOURS', 6),
    'image_registries' => array_values(array_filter(array_map('trim', explode(',', (string) env(
        'DISCOVER_IMAGE_REGISTRIES',
        'docker.io,ghcr.io,quay.io,lscr.io,registry.gitlab.com,gcr.io,mcr.microsoft.com,public.ecr.aws,docker.elastic.co,codeberg.org',
    ))))),

];
