<?php

return [
    // Master switch for the /mcp endpoint and the OAuth endpoints.
    'enabled' => (bool) env('PELICAN_MCP_ENABLED', true),

    // RFC 7591 Dynamic Client Registration (used by Claude.ai, ChatGPT, MCP Inspector...).
    'allow_dynamic_registration' => (bool) env('PELICAN_MCP_ALLOW_DCR', true),

    // Client ID Metadata Documents (MCP 2025-11-25): an https URL used as client_id.
    'allow_client_metadata_documents' => (bool) env('PELICAN_MCP_ALLOW_CIMD', true),

    // Personal access tokens created from the panel (Claude Code, Cursor, scripts...).
    'allow_personal_tokens' => (bool) env('PELICAN_MCP_ALLOW_PERSONAL_TOKENS', true),

    // Whether admins may grant admin:* scopes to AI clients at all.
    'allow_admin_scopes' => (bool) env('PELICAN_MCP_ALLOW_ADMIN_SCOPES', true),

    // OAuth access token lifetime in seconds.
    'access_token_ttl' => (int) env('PELICAN_MCP_ACCESS_TTL', 3600),

    // OAuth refresh token lifetime in days (rotated on every use).
    'refresh_token_ttl_days' => (int) env('PELICAN_MCP_REFRESH_TTL_DAYS', 30),

    // Requests per minute per token on /mcp.
    'rate_limit' => (int) env('PELICAN_MCP_RATE_LIMIT', 120),

    // Tools shown to AI clients: "compact" (search + query + execute scripts, fewest tokens),
    // "full" (one tool per action) or "all". A client can override it with ?tools=... on the URL.
    'tool_mode' => (string) env('PELICAN_MCP_TOOL_MODE', 'compact'),

    // Maximum panel calls one query/execute script may make.
    'script_max_calls' => (int) env('PELICAN_MCP_SCRIPT_MAX_CALLS', 50),

    // Results longer than this many characters are cut (0 = no limit).
    'max_result_chars' => (int) env('PELICAN_MCP_MAX_RESULT_CHARS', 60000),

    // Maximum bytes returned by read_file (falls back to the panel's editor limit).
    'max_file_read' => (int) env('PELICAN_MCP_MAX_FILE_READ', 1024 * 1024),
];
