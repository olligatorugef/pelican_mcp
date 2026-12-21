# Pelican MCP

A [Model Context Protocol](https://modelcontextprotocol.io) server for Pelican Panel.
Connect **Claude (claude.ai, Desktop, Code), ChatGPT, Cursor, VS Code** or any MCP client to your panel and let the AI manage your game servers, **limited to exactly what you allow**.

## Features

- **Streamable HTTP** MCP endpoint at `https://your-panel/mcp` (protocol 2024-11-05 → 2025-11-25).
- **OAuth 2.1 built in**, nothing to configure:
  - Authorization code + **PKCE (S256, mandatory)**, rotating refresh tokens.
  - **Dynamic Client Registration** (RFC 7591) and **Client ID Metadata Documents** (MCP 2025-11-25), so Claude.ai / ChatGPT connectors work by pasting the URL.
  - Protected Resource Metadata (RFC 9728) and Authorization Server Metadata (RFC 8414) discovery, token revocation (RFC 7009).
  - Consent screen behind the panel's own login and 2FA.
- **Personal tokens** (`pmcp_…`) for Claude Code, Cursor, scripts, with expiry.
- **Fine-grained consent**: the user picks the scopes *and* the servers (all, or a selection).
- **Never more than the user**: every tool also checks the user's real panel permission on the server (owner, subuser permissions, admin roles and node restrictions). Admin tools are hidden from non-admins.
- **Audit**: actions land in the server activity log, tagged `via: mcp` with the connection name.
- Users see and revoke their connections in **AI connections** (user menu). Root admins see every connection in **Admin → Advanced → AI connections (MCP)** and can revoke all at once.
- Rate limited per connection, CORS enabled for browser clients, no session/cookie on MCP endpoints.

## Scopes and tools

| Scope | Tools |
|---|---|
| `servers:read` | `list_servers`, `get_server`, `get_server_resources`, `get_activity_log`, `get_startup` |
| `servers:power` | `power_action` (start / stop / restart / kill) |
| `servers:console` | `send_command`, `read_console` |
| `files:read` | `list_files`, `read_file`, `search_files`, `get_file_download_url` |
| `files:write` | `write_file`, `create_folder`, `rename_files`, `copy_file`, `delete_files`, `compress_files`, `decompress_file`, `chmod_files`, `pull_file` |
| `backups` | `list_backups`, `create_backup`, `restore_backup`, `delete_backup`, `toggle_backup_lock`, `get_backup_download_url` |
| `databases` | `list_databases`, `create_database`, `rotate_database_password`, `delete_database` |
| `schedules` | `list_schedules`, `create_schedule`, `update_schedule`, `delete_schedule`, `run_schedule`, `add_schedule_task`, `delete_schedule_task` |
| `settings` | `rename_server`, `set_server_description`, `update_startup_variable`, `set_docker_image`, `reinstall_server` |
| `network` | `list_allocations`, `add_allocation`, `set_primary_allocation`, `set_allocation_notes`, `remove_allocation` |
| `users` | `list_subuser_permissions`, `list_subusers`, `add_subuser`, `update_subuser`, `remove_subuser` |
| `admin:read` | `admin_overview`, `admin_list_nodes`, `admin_list_users`, `admin_list_eggs`, `admin_list_free_allocations` |
| `admin:write` | `admin_suspend_server`, `admin_update_server_limits`, `admin_create_server`, `admin_delete_server`, `admin_create_user` |

## Connect

**Claude.ai / Claude Desktop** → Settings → Connectors → *Add custom connector* → `https://your-panel/mcp`.
**ChatGPT** → Settings → Connectors (developer mode) → *Create* → same URL, authentication *OAuth*.

**Claude Code**
```bash
claude mcp add --transport http pelican https://your-panel/mcp
# or with a personal token
claude mcp add --transport http pelican https://your-panel/mcp --header "Authorization: Bearer pmcp_..."
```

**Cursor / VS Code / others**
```json
{ "mcpServers": { "pelican": { "url": "https://your-panel/mcp", "headers": { "Authorization": "Bearer pmcp_..." } } } }
```

## Requirements

- Pelican Panel 1.0+ (plugin API 1), served over **HTTPS** with a public `APP_URL` for OAuth clients such as Claude.ai and ChatGPT.
- The paths `/mcp`, `/oauth/mcp/*` and `/.well-known/oauth-*` must reach Laravel (default nginx/Apache configs do).

## Settings

Admin → Plugins → Pelican MCP → Settings: enable/disable, dynamic registration, metadata documents, personal tokens, admin scopes, token lifetimes, rate limit, max file size for `read_file`. Stored as `PELICAN_MCP_*` variables in `.env`.

## Extending

Other plugins can add tools: create a class extending `Xolli\PelicanMcp\Mcp\Tools\ToolGroup` and append it to `Xolli\PelicanMcp\Mcp\ToolRegistry::$groups` in a service provider.

## Security notes

- Tokens are stored as SHA-256 hashes; codes are single use and expire after 10 minutes.
- Redirect URIs are matched exactly (any port allowed for loopback, RFC 8252).
- Metadata document URLs are fetched over https only, never towards private IP ranges.
- `pelican-mcp:prune` runs daily to remove expired codes, dead tokens and unused clients.
