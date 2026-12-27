# Product

<!-- impeccable:product-schema 1 -->

## Platform

web

## Users

Developers who work with one or several coding agents (Claude Code, Antigravity, Cursor, Codex) on several repositories and machines, alone or in a team. They come to the interface to settle a conflict, find or correct a memory, and create a key. The agents are the other users, through MCP, REST and the plugins.

## Product Purpose

Mnemo is the open source, self-hosted memory of coding agents: what one session decided or learned is known by the next one, whatever the agent. It succeeds when an agent starts a session already knowing the project, and when a human rarely has to intervene.

## Positioning

A memory in the manner of Mem0, open source and made for code: attached to a git repository and to its files, shared by every agent, with the conflicts settled by a human.

## Operating Context

- One project per git repository. Mnemo guesses it from the remote or the directory, and accepts an unknown one.
- The plugins read and write without being asked: context at the start of a session, memories of each file read, learning at the end.
- One server for one person or one team, behind a proxy.

## Capabilities and Constraints

- A memory: a text of 1,000 characters at most, a type (decision, convention, learning, preference, fact), files, an agent, a session, an audience, a history.
- Learning applies what is new by itself. Only what contradicts a memory without certainty waits for a human.
- Any server with the OpenAI API, for chat and for embeddings.
- Memories are written in English, whatever the language of the user. The interface is in English and French, kept in sync. Light and dark. WCAG 2.1 AA.
- Undecided: a generic memory for any application, beyond coding agents.

## Brand Commitments

- Name: Mnemo. Mark: the M with a swept V.
- Visual direction set by the owner for V2: the "Sweep" poster, see DESIGN.md.
- Public screenshots show the Acme Shop demo only, in English.
