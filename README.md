# Pelican MCP

![Pelican MCP](https://raw.githubusercontent.com/olligatorugef/pelican_mcp/main/docs/cover.png)

🇫🇷 [Lire en français](https://github.com/olligatorugef/pelican_mcp/blob/main/README.fr.md)

A [Model Context Protocol](https://modelcontextprotocol.io) server for Pelican Panel.
Connect **Claude (claude.ai, Desktop, Code), ChatGPT, Cursor, VS Code** or any MCP client to your panel and let the AI manage your game servers, **limited to exactly what you allow**.

![Connect an AI app](https://raw.githubusercontent.com/olligatorugef/pelican_mcp/main/docs/screen-1.png)

![Manage AI connections](https://raw.githubusercontent.com/olligatorugef/pelican_mcp/main/docs/screen-2.png)

## Compact mode: 90 % fewer tokens

By default the AI sees **3 tools instead of 89**:

| Tool | What it does |
|---|---|
| `search` | Lists the panel functions this connection may use; returns argument details only when asked. |
| `query` | Runs a **read-only** script: safe to auto-approve in your AI app. |
| `execute` | Runs a script that may change things (power, files, backups...). |

Scripts use a small JavaScript subset, so one call can chain many panel actions and return only what matters:

```js
// "Restart every running server above 90 % memory"
for (const s of list_servers({})) {
  const r = get_server_resources({ server: s.id })
  if (r.state == "running" && r.memory_mb > 0.9 * s.limits.memory_mb)
    power_action({ server: s.id, signal: "restart" })
}
```

Measured on a panel with 87 servers and every scope granted:

| | Full mode | Compact mode |
|---|---|---|
| Tool definitions sent with every message | ~10,300 tokens | **~1,000 tokens** |
| "Which servers are running?" | `list_servers`: ~15,000 tokens | one `query`: a few hundred tokens |

The script engine is written in plain PHP. It can only compute values and call the panel functions. It has no access to PHP, files, the network or processes. Every call still goes through the connection's scopes and the user's real permissions. Each script is limited in calls (50 by default), operations and time.

Prefer one tool per action? Choose **Full** or **Both** in the plugin settings, or add `?tools=full` (or `?tools=all`) to the connector URL for a single client.

## Features

- **Streamable HTTP** MCP endpoint at `https://your-panel/mcp` (protocol 2024-11-05 → 2025-11-25).
- **OAuth 2.1 built in**, nothing to configure:
  - Authorization code + **PKCE (S256, mandatory)**, rotating refresh tokens.
  - **Dynamic Client Registration** (RFC 7591) and **Client ID Metadata Documents** (MCP 2025-11-25), so Claude.ai / ChatGPT connectors work by pasting the URL.
  - Protected Resource Metadata (RFC 9728) and Authorization Server Metadata (RFC 8414) discovery, token revocation (RFC 7009).
  - Consent screen behind the panel's own login and 2FA.
- **Connections that end on their own**: a new password signs every AI app out (like panel sessions); removing a subuser takes that server out of their connections (a connection left with no server is revoked); an old refresh token used again means it leaked, so the whole connection is revoked (30 second grace for client retries).
- **Made for AIs**: `diagnose_server` checks a server in one call (state, limits, console) and explains known problems (out of memory, port in use, wrong Java, EULA, crash, missing dependency, lag...); `send_command_and_wait` returns only what the command printed; `read_file` can return the last lines, a range or the matching lines of a big log. `edit_file` replaces a piece of a file without sending it all back, `set_config_value` changes one setting (.properties, .env, .ini, .toml, .yml) and `wait_for_state` waits until a server is up or down.
- **Personal tokens** (`pmcp_…`) for Claude Code, Cursor, scripts, with expiry.
- **Fine-grained consent**: one-click presets (*Read only*, *Manage my servers*, *Everything*) or scope by scope, plus the servers (all, or a selection). Every scope is always offered, whatever the client requests, and reconnecting an app starts from what it had before.
- **Tool by tool**: the small arrow next to each category opens its tools, to turn single ones off (for example *Files* without *delete_files*). Turned-off tools are hidden from the AI and refused by the server.
- **Edit permissions later**: change the scopes and servers of a connection from **AI connections**, without reconnecting the AI app.
- **Never more than the user**: every tool also checks the user's real panel permission on the server (owner, subuser permissions, admin roles and node restrictions). Admin tools are hidden from non-admins.
- **Audit**: everything the AI does is marked in the activity log, the panel's own entries included: a robot icon, "via MCP · connection name" under the event, and a **Via MCP** filter.
- **Send files from the computer**: `get_file_upload_url` gives a 15 minute upload link. An AI with a shell (Claude Code, for example) sends files straight from the computer to the server with `curl`, binary files too (.jar, .zip, maps), without going through the conversation.
- Users see and revoke their connections in **AI connections** (user menu). Root admins see every connection in **Admin → Advanced → AI connections (MCP)** and can revoke all at once.
- Rate limited per connection, CORS enabled for browser clients, no session/cookie on MCP endpoints.

## Scopes and tools

| Scope | Tools |
|---|---|
| `servers:read` | `list_servers`, `get_server`, `get_server_resources`, `get_activity_log`, `get_startup`, `diagnose_server`, `wait_for_state`, `whoami` |
| `servers:power` | `power_action` (start / stop / restart / kill) |
| `servers:console` | `send_command`, `send_command_and_wait`, `read_console` |
| `files:read` | `list_files`, `read_file`, `search_files`, `get_file_download_url` |
| `files:write` | `write_file`, `edit_file`, `set_config_value`, `create_folder`, `rename_files`, `copy_file`, `delete_files`, `compress_files`, `decompress_file`, `chmod_files`, `pull_file`, `get_file_upload_url` |
| `backups` | `list_backups`, `create_backup`, `restore_backup`, `delete_backup`, `toggle_backup_lock`, `get_backup_download_url` |
| `databases` | `list_databases`, `create_database`, `rotate_database_password`, `delete_database` |
| `schedules` | `list_schedules`, `create_schedule`, `update_schedule`, `delete_schedule`, `run_schedule`, `add_schedule_task`, `update_schedule_task`, `delete_schedule_task` |
| `settings` | `rename_server`, `set_server_description`, `update_startup_variable`, `set_docker_image`, `reinstall_server` |
| `network` | `list_allocations`, `add_allocation`, `set_primary_allocation`, `set_allocation_notes`, `remove_allocation` |
| `users` | `list_subuser_permissions`, `list_subusers`, `add_subuser`, `update_subuser`, `remove_subuser` |
| `admin:read` | `admin_overview`, `admin_list_nodes`, `admin_list_users`, `admin_list_eggs`, `admin_list_free_allocations`, `admin_list_servers`, `admin_get_egg`, `admin_export_egg`, `admin_list_roles`, `admin_node_usage`, `admin_list_database_hosts`, `admin_list_mounts` |
| `admin:write` | `admin_suspend_server`, `admin_update_server_limits`, `admin_create_server`, `admin_delete_server`, `admin_create_user`, `admin_update_user`, `admin_delete_user`, `admin_change_server_owner`, `admin_set_node_maintenance`, `admin_create_allocations`, `admin_import_egg`, `admin_update_egg`, `admin_delete_egg`, `admin_change_server_egg`, `admin_attach_mount` |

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

Admin → Plugins → Pelican MCP → Settings: enable/disable, tool mode (compact / full / both), max calls per script, dynamic registration, metadata documents, personal tokens, admin scopes, token lifetimes, rate limit, max file size for `read_file`. Stored as `PELICAN_MCP_*` variables in `.env`.

## Extending

Other plugins can add tools (Database Manager, Anti-VPN, System Status Monitor, VS Code and Mod Bisect do): create a class extending `Xolli\PelicanMcp\Mcp\Tools\ToolGroup` and append it to `Xolli\PelicanMcp\Mcp\ToolRegistry::$groups` in a service provider.

## Security notes

- Tokens are stored as SHA-256 hashes; codes are single use and expire after 10 minutes.
- Redirect URIs are matched exactly (any port allowed for loopback, RFC 8252).
- Metadata document URLs are fetched over https only, never towards private IP ranges.
- `pelican-mcp:prune` runs daily to remove expired codes, dead tokens and unused clients.
