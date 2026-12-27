# Plugin Claude Code « mnemo »

Branche Claude Code sur Mnemo, la mémoire du projet :

- serveur MCP `mnemo` (`search`, `file_context`, `add_memory`, `learn`...) ;
- `SessionStart` : mémoire du projet (conventions, décisions, préférences) dans le contexte ;
- `PostToolUse` sur `Read` : mémoires liées au fichier lu ;
- `SessionEnd` et `PreCompact` : la partie nouvelle du transcript part vers `learn`, secrets masqués.
  Ce qui est nouveau est enregistré ; ce qui contredit une mémoire attend dans « À valider ».

Dépendance : `python3` (bibliothèque standard seulement).

## Installer dans un projet

Dans `.claude/settings.json` du projet (commité, partagé avec l'équipe) :

```json
{
  "extraKnownMarketplaces": {
    "mnemo": { "source": { "source": "github", "repo": "quentinRogeret34/Mnemo" } }
  },
  "enabledPlugins": { "mnemo@mnemo": true },
  "env": {
    "MNEMO_URL": "https://mnemo.exemple.com"
  }
}
```

Dans `.claude/settings.local.json` (non commité), la clé créée dans « Clés d'API » :

```json
{ "env": { "MNEMO_API_KEY": "gk_..." } }
```

Depuis un clone local du dépôt, remplacer la source par
`{ "source": "directory", "path": "/chemin/vers/le/depot" }`.

## Projet

Rien à déclarer : le projet est déduit de git. Le plugin envoie `MNEMO_PROJECT` s'il est posé, le dépôt distant
(`origin`, sinon le premier des autres) et le dossier du dépôt, le même pour ses sous-dossiers et ses worktrees.
Le serveur cherche dans cet ordre ; le dossier ne sert que sur la machine du serveur.
Un projet inconnu est créé à la première session : slug de `MNEMO_PROJECT`, sinon nom du dépôt, sinon nom du dossier.
Il rejoint les groupes du propriétaire de la clé. Une clé limitée à certains projets ne crée rien.

## Variables

| Variable | Rôle |
|---|---|
| `MNEMO_URL` | Adresse du serveur. Défaut : `http://localhost:8080`. |
| `MNEMO_PROJECT` | Facultative : slug du projet, pour ne pas le déduire du dépôt (monorepo, dépôt renommé). |
| `MNEMO_API_KEY` | Clé d'API, créée dans « Clés d'API ». Inutile seulement si le serveur est en `APP_ACCESS_ROLE=PUBLIC_ACCESS`. |
| `MNEMO_DISABLED` | `1` coupe les hooks. |
| `MNEMO_CAPTURE` | `0` coupe l'envoi des transcripts. |
