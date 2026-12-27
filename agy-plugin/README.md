# Plugin Antigravity (`agy`) « mnemo »

Branche Antigravity (`agy` CLI, IDE et App) sur Mnemo, la mémoire du projet :

- serveur MCP `mnemo` (`search`, `file_context`, `add_memory`, `learn`...) ;
- `SessionStart` : mémoire du projet (conventions, décisions, préférences) et consignes de recherche (`search`, `file_context`) / capture (`add_memory`) injectées au démarrage de session ;
- `PreInvocation` : recherche automatique du contexte proche de chaque nouveau prompt utilisateur (`POST /api/prompt-context`, dédupliqué par prompt) + injection des contextes de fichiers en attente ;
- `PostToolUse` (`read_file|view_file|edit_file|write_file|replace_file_content|multi_replace_file_content`) : mémoires liées aux fichiers lus ou édités ;
- `Stop` : la partie nouvelle du transcript part vers `learn` en arrière-plan, secrets masqués.
  Ce qui est nouveau est enregistré ; ce qui contredit une mémoire attend dans « À valider ».

Dépendance : `python3` (bibliothèque standard seulement).

## Installer

### Option 1 : Installation globale via `agy`

Depuis un clone local du dépôt :

```bash
agy plugin install /chemin/vers/le/depot/agy-plugin
```

Ou depuis GitHub :

```bash
agy plugin install https://github.com/quentinRogeret34/Mnemo/tree/main/agy-plugin
```

### Option 2 : Partager par projet via `.agents/plugins.json`

Dans `.agents/plugins.json` à la racine du projet :

```json
{
  "entries": [
    { "path": "/chemin/vers/le/depot", "include_only": ["agy-plugin"] }
  ]
}
```

## Variables d'environnement (hooks)

Exposez ces variables dans votre shell (ou votre environnement de projet) avant de lancer `agy`, **ou** renseignez directement `url` et `headers.Authorization` dans `mcp_config.json` du plugin installé (`~/.gemini/config/plugins/mnemo/mcp_config.json`) : les hooks s'y replient automatiquement si `MNEMO_URL` ou `MNEMO_API_KEY` ne sont pas définies dans le shell (utile pour Antigravity IDE/App).

```bash
export MNEMO_URL="https://mnemo.exemple.com"
export MNEMO_API_KEY="gk_..."
```

| Variable | Rôle |
|---|---|
| `MNEMO_URL` | Adresse du serveur. Défaut : `http://localhost:8080`. |
| `MNEMO_PROJECT` | Facultative : slug du projet, pour ne pas le déduire du dépôt (monorepo, dépôt renommé). |
| `MNEMO_API_KEY` | Clé d'API, créée dans « Clés d'API ». Inutile seulement si le serveur est en `APP_ACCESS_ROLE=PUBLIC_ACCESS`. |
| `MNEMO_DISABLED` | `1` coupe les hooks. |
| `MNEMO_CAPTURE` | `0` coupe l'envoi des transcripts. |

## Serveur MCP distant ou protégé par clé d'API

Par défaut, `mcp_config.json` pointe vers `http://localhost:8080/mcp`.
Antigravity ne développe pas les variables d'environnement (`${VAR}`) dans `mcp_config.json` : pour un serveur distant ou protégé par `MNEMO_API_KEY`, déclarez le serveur `mnemo` dans `~/.gemini/config/mcp_config.json` avec son URL et son jeton explicites :

```json
{
  "mcpServers": {
    "mnemo": {
      "url": "https://mnemo.exemple.com/mcp",
      "headers": {
        "Authorization": "Bearer gk_..."
      }
    }
  }
}
```

## Projet

Rien à déclarer : le projet est déduit de git. Le plugin envoie `MNEMO_PROJECT` s'il est posé, le dépôt distant
(`origin`, sinon le premier des autres) et le dossier du dépôt, le même pour ses sous-dossiers et ses worktrees.
Le serveur cherche dans cet ordre ; le dossier ne sert que sur la machine du serveur.
Un projet inconnu est créé à la première session : slug de `MNEMO_PROJECT`, sinon nom du dépôt, sinon nom du dossier.
Il rejoint les groupes du propriétaire de la clé. Une clé limitée à certains projets ne crée rien.
