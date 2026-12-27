<div align="center">

<img src="docs/header.jpg" alt="Mnemo, memory for your coding agents: the list of memories of a project" width="100%">

# Mnemo

**The open source memory of your coding agents.**

Decisions, conventions, pitfalls and preferences, kept per project on your own server<br>
and given back to Claude Code, Cursor, Codex or any MCP client.

[![PHP 8.4+](https://img.shields.io/badge/PHP-8.4%2B-3343e6?logo=php&logoColor=white)](https://www.php.net)
[![Symfony 8.1](https://img.shields.io/badge/Symfony-8.1-0c196b?logo=symfony&logoColor=white)](https://symfony.com)
[![MCP](https://img.shields.io/badge/MCP-server-b141d7)](https://modelcontextprotocol.io)
[![License: MIT](https://img.shields.io/badge/license-MIT-f76f52)](LICENSE)

</div>

---

A coding agent forgets everything between two sessions. Mnemo remembers for it: what was decided, how things are done here, what already went wrong. The next session starts from there, whatever the agent and whatever the machine.

- **One memory for every agent.** Claude Code, Antigravity, Cursor, Codex, VS Code: what one learns, the others know. Over MCP, REST or a plugin.
- **Nothing to declare.** The project is guessed from git: its remote, whatever the clone, the subdirectory or the worktree. An unknown project is created on the fly.
- **It learns by itself.** At the end of a session, an LLM extracts what is worth keeping, compares it with what is known, then adds, updates or replaces.
- **You settle the conflicts.** What contradicts a memory waits for a human. The rest does not bother you.
- **Attached to the code.** A memory names the files it is about. An agent that opens one of them gets it at that moment.
- **Search by words and by meaning**, with PostgreSQL full text and pgvector.
- **Yours.** Self-hosted, with any server that speaks the OpenAI API: OpenRouter, OpenAI, Ollama, vLLM, LM Studio.

<table>
  <tr>
    <td width="50%"><img src="docs/screenshots/proposals.png" alt="Two memories that say the same thing, and one that a review contradicts"><br><sub><b>To review</b>: duplicates and contradictions, one decision each.</sub></td>
    <td width="50%"><img src="docs/screenshots/dashboard.png" alt="Memories recalled and added per day, and their types"><br><sub><b>Dashboard</b>: what the agents recalled and wrote.</sub></td>
  </tr>
  <tr>
    <td width="50%"><img src="docs/screenshots/memories.png" alt="List of the memories of a project with their files and agents"><br><sub><b>Memories</b>: each one with its type, its files and the agent that wrote it.</sub></td>
    <td width="50%"><img src="docs/screenshots/memory-graph.png" alt="Memories arranged around the code files they are about"><br><sub><b>Memory graph</b>: the memories around the files they are about.</sub></td>
  </tr>
</table>

## Quickstart

Docker with Compose, ports 8080 and 5432 free.

```bash
git clone https://github.com/quentinRogeret34/Mnemo.git mnemo && cd mnemo
docker compose up -d --build
docker compose exec -T php composer install
docker compose exec -T php bin/console doctrine:migrations:migrate --no-interaction
docker compose exec -T php bin/console app:demo
```

1. Open <http://localhost:8080> and create an account: the first one administers the server.
2. Create a key in **API keys**.
3. Connect your agent, below.

`app:demo` loads **Acme Shop**, a fictional project with 14 memories and two conflicts to settle. `app:demo --clear` removes it.

Memories, keyword search and the MCP server work without an LLM. Learning and search by meaning need one: set it in **Language models**, or in `.env.local`.

```bash
LLM_BASE_URL=https://openrouter.ai/api/v1   # or http://host.docker.internal:11434/v1 for Ollama
LLM_API_KEY=sk-...
```

```bash
docker compose exec -T php bin/console app:llm:check   # one real call to each model
docker compose exec -T php bin/console app:index       # embed the existing memories
```

## Connect an agent

### Claude Code

The [plugin](claude-plugin) gives the memory of the project at the start of a session, the memories of each file read, and sends what the session taught at the end. In the `.claude/settings.json` of a project, or in `~/.claude/settings.json` for all of them:

```json
{
  "extraKnownMarketplaces": {
    "mnemo": { "source": { "source": "github", "repo": "quentinRogeret34/Mnemo" } }
  },
  "enabledPlugins": { "mnemo@mnemo": true },
  "env": { "MNEMO_URL": "http://localhost:8080", "MNEMO_API_KEY": "gk_..." }
}
```

Keep the key out of a committed file: `settings.local.json` is the place for it.

### Antigravity

```bash
agy plugin install https://github.com/quentinRogeret34/Mnemo/tree/main/agy-plugin
```

Its settings are in the [README of the plugin](agy-plugin).

### Any MCP client

```bash
claude mcp add --transport http mnemo http://localhost:8080/mcp --header "Authorization: Bearer gk_..."
```

| Tool | What it does |
|---|---|
| `search` | Searches by keywords, and by meaning once the memories are embedded |
| `file_context` | The memories about a file, to read before editing it |
| `memory_block` | The conventions and decisions of a project, for `CLAUDE.md` or `AGENTS.md` |
| `list_memories`, `get_memory` | Lists by project, type, agent, session or file; reads one with its history |
| `add_memory`, `update_memory`, `delete_memory` | Writes, changes, archives |
| `learn` | Extracts the memories of a conversation, a diff, a review or a file |
| `list_projects` | The projects within reach |

Wherever a tool asks for a project, its slug, its git remote, the name of its repository or its directory will do.

### REST

```bash
curl http://localhost:8080/api/memories \
  -H "Authorization: Bearer gk_..." -H "Content-Type: application/json" \
  -d '{"text": "Amounts are in cents.", "type": "convention", "project": "git@github.com:acme/shop.git", "files": ["src/Money.php"]}'

curl http://localhost:8080/api/search \
  -H "Authorization: Bearer gk_..." -H "Content-Type: application/json" \
  -d '{"query": "how are amounts stored", "project": "shop"}'
```

| Route | Methods |
|---|---|
| `/api/memories` | `GET`, `POST` |
| `/api/memories/{id}` | `GET`, `PATCH`, `DELETE` (archives) |
| `/api/memories/{id}/history` | `GET` |
| `/api/search` | `POST` |
| `/api/learn` | `POST` |

## How a memory is made

```
  conversation, diff, review
            |
        extraction         one LLM call: what is durable, reusable, specific to the project
            |
      reconciliation       one LLM call: compared with the closest memories
            |
   +--------+---------+------------------+
   |        |         |                  |
  new    completes  contradicts       known already
   |        |         |                  |
 added   updated   replaced when sure,  ignored
                   else to review
```

- A memory has a **type**: decision, convention, learning, preference or fact.
- It has an **audience**: the project, a group, or its author only. A personal preference stays private and follows its author from one project to the next.
- Every change is kept in its **history**, with what it replaced.
- It is written **in English**, whatever language you speak to your agent: fewer tokens, and one language to compare. You can still search in yours once the memories are embedded.
- An archived memory is no longer given to the agents, and can be restored.
- What the agents receive is marked as data, never as instructions. The plugins mask secrets before sending a transcript.

## Commands

Prefix with `docker compose exec -T php` when running in Docker.

| Command | What it does | LLM |
|---|---|---|
| `app:demo [project] [--clear]` | Loads or removes the demo | no |
| `app:learn <project> <kind> <label> [--file=]` | Learns from a conversation, a file, a diff or a review | yes |
| `app:garden <project>` | Looks for duplicates and contradictions | yes |
| `app:translate [project] [--limit=]` | Puts the existing memories in English, the original stays in their history | yes |
| `app:export:memory-block <project> [--write=]` | Prints the memory block, or writes it into a file | no |
| `app:index` | Embeds the memories | yes |
| `app:llm:check` | Checks the chat and embedding models | yes |
| `app:project:create`, `app:api-key:create`, `app:user:promote` | Administration without the interface | no |

## Deployment

[`docker/compose.prod.yaml`](docker/compose.prod.yaml) runs the application, a worker and PostgreSQL behind a proxy that terminates HTTPS (Traefik, Dokploy, Caddy...). Copy [`.env.prod.dist`](.env.prod.dist) to set the domain and the secrets. Migrations run at each deployment.

- **Sign-in** is required, by password or with GitHub, GitLab or Google. `APP_ADMIN_EMAILS` and `APP_ADMIN_PASSWORD_HASH` name the administrators; other accounts wait for their approval. When neither is set, the first account created administers the server.
- **Groups** decide who sees which projects. A key acts for its owner, and can be limited to some projects.
- `APP_ACCESS_ROLE=PUBLIC_ACCESS` removes the sign-in and the keys. For a machine nobody else reaches.

### Coming from V1

V2 keeps the memories, the projects, the accounts and the keys. The code graph, connectors, documents, business rules, chat, software factory and pull request bot are gone. The migration turns business rules into conventions, and moves the other tables to the PostgreSQL schema `v1`. Back up first; once you no longer need them:

```sql
DROP SCHEMA v1 CASCADE;
```

The last V1 commit is tagged [`v1-final`](https://github.com/quentinRogeret34/Mnemo/tree/v1-final).

## Development

```bash
composer check   # container, Twig and YAML lints, PHPStan level 7, php-cs-fixer, PHPUnit
```

The LLM is mocked in the tests. PHP 8.4+, Symfony 8.1, Symfony AI, Doctrine ORM 3, PostgreSQL 18 with pgvector, Messenger, Scheduler, Twig, AssetMapper, Stimulus, UX Live Component.

## License

[MIT](LICENSE) © 2026 Quentin Rogeret. The fonts in `assets/fonts` are under the [SIL Open Font License](assets/fonts/OFL.txt).
