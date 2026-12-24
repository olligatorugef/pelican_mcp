# Pelican MCP

![Pelican MCP](https://raw.githubusercontent.com/olligatorugef/pelican_mcp/main/docs/cover.fr.png)

🇬🇧 [Read in English](https://github.com/olligatorugef/pelican_mcp/blob/main/README.md)

Un serveur [Model Context Protocol](https://modelcontextprotocol.io) pour Pelican Panel.
Connectez **Claude (claude.ai, Desktop, Code), ChatGPT, Cursor, VS Code** ou n'importe quel client MCP à votre panel et laissez l'IA gérer vos serveurs de jeu, **limitée exactement à ce que vous autorisez**.

![Connecter une app IA](https://raw.githubusercontent.com/olligatorugef/pelican_mcp/main/docs/screen-1.fr.png)

![Gérer les connexions IA](https://raw.githubusercontent.com/olligatorugef/pelican_mcp/main/docs/screen-2.fr.png)

## Mode compact : 90 % de tokens en moins

Par défaut, l'IA voit **3 outils au lieu de 89** :

| Outil | Ce qu'il fait |
|---|---|
| `search` | Liste les fonctions du panel que cette connexion peut utiliser ; ne donne le détail des arguments que sur demande. |
| `query` | Lance un script **en lecture seule** : vous pouvez l'approuver automatiquement dans votre app IA. |
| `execute` | Lance un script qui peut changer des choses (alimentation, fichiers, sauvegardes...). |

Les scripts utilisent un petit sous-ensemble de JavaScript : un seul appel peut enchaîner plusieurs actions du panel et ne renvoyer que l'essentiel :

```js
// "Redémarre chaque serveur allumé au-dessus de 90 % de mémoire"
for (const s of list_servers({})) {
  const r = get_server_resources({ server: s.id })
  if (r.state == "running" && r.memory_mb > 0.9 * s.limits.memory_mb)
    power_action({ server: s.id, signal: "restart" })
}
```

Mesuré sur un panel de 87 serveurs avec tous les scopes accordés :

| | Mode complet | Mode compact |
|---|---|---|
| Définitions d'outils envoyées à chaque message | ~10 300 tokens | **~1 000 tokens** |
| « Quels serveurs sont allumés ? » | `list_servers` : ~15 000 tokens | un `query` : quelques centaines de tokens |

Le moteur de scripts est écrit en PHP pur. Il peut seulement calculer des valeurs et appeler les fonctions du panel. Il n'a accès ni à PHP, ni aux fichiers, ni au réseau, ni aux processus. Chaque appel passe toujours par les scopes de la connexion et les vraies permissions de l'utilisateur. Chaque script est limité en appels (50 par défaut), en opérations et en temps.

Vous préférez un outil par action ? Choisissez **Complet** ou **Les deux** dans les réglages du plugin, ou ajoutez `?tools=full` (ou `?tools=all`) à l'URL du connecteur pour un seul client.

## Fonctionnalités

- Point d'accès MCP **Streamable HTTP** à `https://votre-panel/mcp` (protocole 2024-11-05 → 2025-11-25).
- **OAuth 2.1 intégré**, rien à configurer :
  - Code d'autorisation + **PKCE (S256, obligatoire)**, jetons de rafraîchissement renouvelés.
  - **Enregistrement dynamique des clients** (RFC 7591) et **Client ID Metadata Documents** (MCP 2025-11-25) : les connecteurs Claude.ai / ChatGPT marchent en collant l'URL.
  - Découverte par Protected Resource Metadata (RFC 9728) et Authorization Server Metadata (RFC 8414), révocation des jetons (RFC 7009).
  - Écran d'accord derrière la connexion et la 2FA du panel.
- **Connexions qui se ferment toutes seules** : un nouveau mot de passe déconnecte toutes les applis IA (comme les sessions du panel) ; retirer un sous-utilisateur enlève ce serveur de ses connexions (une connexion sans serveur restant est révoquée) ; un ancien refresh token réutilisé veut dire qu'il a fuité, donc toute la connexion est révoquée (30 secondes de tolérance pour les nouvelles tentatives du client).
- **Pensé pour les IA** : `diagnose_server` vérifie un serveur en un appel (état, limites, console) et explique les problèmes connus (mémoire pleine, port déjà utilisé, mauvaise version de Java, EULA, crash, dépendance manquante, lag...) ; `send_command_and_wait` renvoie seulement ce que la commande a affiché ; `read_file` peut renvoyer les dernières lignes, une plage ou les lignes qui contiennent un texte d'un gros log. `edit_file` remplace un morceau de fichier sans le renvoyer en entier, `set_config_value` change un réglage (.properties, .env, .ini, .toml, .yml) et `wait_for_state` attend qu'un serveur soit démarré ou arrêté.
- **Jetons personnels** (`pmcp_…`) pour Claude Code, Cursor et les scripts, avec date d'expiration.
- **Accord précis** : préréglages en un clic (*Lecture seule*, *Gérer mes serveurs*, *Tout*) ou scope par scope, plus les serveurs (tous, ou une sélection). Tous les scopes sont toujours proposés, quoi que demande le client, et reconnecter une app repart de ce qu'elle avait avant.
- **Outil par outil** : la petite flèche à côté de chaque catégorie déplie ses outils, pour en désactiver un seul (par exemple *Fichiers* sans *delete_files*). Les outils désactivés sont cachés à l'IA et refusés par le serveur.
- **Permissions modifiables après coup** : changez les scopes et les serveurs d'une connexion depuis **Connexions IA**, sans reconnecter l'app IA.
- **Jamais plus que l'utilisateur** : chaque outil vérifie aussi la vraie permission de l'utilisateur sur le serveur (propriétaire, permissions de sous-utilisateur, rôles admin et restrictions de node). Les outils admin sont cachés aux non-admins.
- **Traçabilité** : tout ce que fait l'IA est marqué dans le journal d'activité, y compris les entrées du panel lui-même : une icône robot, « via MCP · nom de la connexion » sous l'événement, et un filtre **Via MCP**.
- **Envoi de fichiers depuis le PC** : `get_file_upload_url` donne un lien d'envoi valable 15 minutes. Une IA qui a un terminal (Claude Code par exemple) envoie les fichiers directement du PC vers le serveur avec `curl`, fichiers binaires compris (.jar, .zip, maps), sans passer par la conversation.
- Les utilisateurs voient et retirent leurs connexions dans **Connexions IA** (menu utilisateur). Les admins root voient toutes les connexions dans **Admin → Avancé → Connexions IA (MCP)** et peuvent tout retirer d'un coup.
- Limite de débit par connexion, CORS activé pour les clients navigateur, aucune session ni cookie sur les points d'accès MCP.

## Scopes et outils

| Scope | Outils |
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

## Connexion

**Claude.ai / Claude Desktop** → Paramètres → Connecteurs → *Ajouter un connecteur personnalisé* → `https://votre-panel/mcp`.
**ChatGPT** → Paramètres → Connecteurs (mode développeur) → *Créer* → même URL, authentification *OAuth*.

**Claude Code**
```bash
claude mcp add --transport http pelican https://votre-panel/mcp
# ou avec un jeton personnel
claude mcp add --transport http pelican https://votre-panel/mcp --header "Authorization: Bearer pmcp_..."
```

**Cursor / VS Code / autres**
```json
{ "mcpServers": { "pelican": { "url": "https://votre-panel/mcp", "headers": { "Authorization": "Bearer pmcp_..." } } } }
```

## Prérequis

- Pelican Panel 1.0+ (API de plugins 1), servi en **HTTPS** avec une `APP_URL` publique pour les clients OAuth comme Claude.ai et ChatGPT.
- Les chemins `/mcp`, `/oauth/mcp/*` et `/.well-known/oauth-*` doivent arriver à Laravel (c'est le cas avec les configurations nginx/Apache par défaut).

## Réglages

Admin → Plugins → Pelican MCP → Réglages : activer/désactiver, mode des outils (compact / complet / les deux), nombre max d'appels par script, enregistrement dynamique, metadata documents, jetons personnels, scopes admin, durée de vie des jetons, limite de débit, taille max des fichiers pour `read_file`. Enregistrés comme variables `PELICAN_MCP_*` dans `.env`.

## Extension

D'autres plugins peuvent ajouter des outils (Database Manager, Anti-VPN, System Status Monitor, VS Code et Mod Bisect le font) : créez une classe qui étend `Xolli\PelicanMcp\Mcp\Tools\ToolGroup` et ajoutez-la à `Xolli\PelicanMcp\Mcp\ToolRegistry::$groups` dans un service provider.

## Sécurité

- Les jetons sont stockés sous forme de hachage SHA-256 ; les codes sont à usage unique et expirent après 10 minutes.
- Les URI de redirection doivent correspondre exactement (tout port accepté pour le loopback, RFC 8252).
- Les URL de metadata documents sont récupérées uniquement en https, jamais vers des plages d'IP privées.
- `pelican-mcp:prune` tourne chaque jour pour supprimer les codes expirés, les jetons morts et les clients inutilisés.
