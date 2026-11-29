<?php

return [
    'mutation_digest_key' => env('AGENT_API_MUTATION_DIGEST_KEY'),
    'audit_retention_days' => (int) env('AGENT_API_AUDIT_RETENTION_DAYS', 365),
    // How long the per-record log of what connected apps changed is kept (#468): two years.
    'record_change_retention_days' => (int) env('AGENT_API_RECORD_CHANGE_RETENTION_DAYS', 730),
    'authentication_attempts_per_minute' => (int) env('AGENT_API_AUTH_ATTEMPTS_PER_MINUTE', 300),
    'token_exchange_attempts_per_minute' => (int) env('AGENT_API_TOKEN_EXCHANGE_ATTEMPTS_PER_MINUTE', 60),
    'authorization_attempts_per_minute' => (int) env('AGENT_API_AUTHORIZATION_ATTEMPTS_PER_MINUTE', 30),
    'client_registrations_per_hour' => (int) env('AGENT_API_CLIENT_REGISTRATIONS_PER_HOUR', 10),
    'mcp_max_body_bytes' => (int) env('AGENT_API_MCP_MAX_BODY_BYTES', 262_144),
    'mcp_max_response_body_bytes' => (int) env('AGENT_API_MCP_MAX_RESPONSE_BODY_BYTES', 1_048_576),
    'mcp_session_ttl_seconds' => (int) env('AGENT_API_MCP_SESSION_TTL_SECONDS', 1800),
    // What MCP tools/list shows: 'toolsets' lists a core set plus the toolsets a
    // session enables (App\Services\Mcp\AgentMcpToolsets); 'all' lists every
    // authorized tool, as `?toolsets=all` does for one connection.
    'mcp_tool_listing' => env('AGENT_API_MCP_TOOL_LISTING', 'toolsets'),
    'mcp_allowed_origins' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('AGENT_API_MCP_ALLOWED_ORIGINS', '')),
    ))),
    'mcp_allowed_hosts' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('AGENT_API_MCP_ALLOWED_HOSTS', '')),
    ))),
    // Application-registered OAuth clients (phr:agent-api:register-first-party-client)
    // that may skip the consent screen once the person has consented to every
    // scope they request. Comma-separated client ids.
    'first_party_oauth_clients' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('AGENT_API_FIRST_PARTY_OAUTH_CLIENTS', '')),
    ))),
];
