---
title: Build a Minecraft Paper Plugin with AI — A Practical Guide
description: How to go from a plain-language idea to a working Paper plugin: writing a good brief, reviewing the plan, testing on a real server, and fixing the first errors.
tags: ai, paper-plugin, minecraft
date: 2026-12-20
---

A good Paper plugin is mostly boring decisions made correctly: the right event, the right config keys, permissions checked in the right place, and no work done on the main thread that should not be there. AI is fast at writing that code. Your job is to give it a brief clear enough that it makes the boring decisions the way you want.

This guide walks through building a plugin with Its2Pawan AI Builder, from prompt to a jar running on a test server.

## Start with a brief, not a wish

"Make a homes plugin" will get you *a* homes plugin, but probably not *your* homes plugin. A brief answers the questions the generator would otherwise guess at:

- **Commands** — exact names, arguments and who can run them. `/sethome [name]`, `/home [name]`, `/delhome <name>`, `/homes`.
- **Permissions** — one node per action, like `homes.use` and `homes.limit.vip`, with sensible defaults.
- **Storage** — flat YAML file, SQLite, or MySQL? For a single server, SQLite or YAML is plenty.
- **Limits and rules** — how many homes per rank, teleport warm-up seconds, cooldowns, blocked worlds.
- **Messages** — should every message live in `messages.yml` so you can reword it? Almost always yes.
- **Target version** — the Minecraft and Paper version you actually run. API differences between versions are the number one cause of "it compiled but exploded on enable".

A brief like that is five minutes of typing and saves an hour of regenerating.

## Review the plan before code exists

Its2Pawan AI Builder shows a plan checkpoint before generating files: the file list, the commands, the config layout. Read it like a reviewer, not a fan. The mistakes that are cheap to fix in a plan are expensive in code:

- A command missing from the list will not exist in the jar.
- Storage chosen as in-memory means homes vanish on restart.
- No `config.yml` in the file list means every number is hard-coded.

If the plan is wrong, say so at the checkpoint and let it re-plan. That is exactly what the checkpoint is for.

## Know the shape of what you downloaded

A typical generated plugin contains:

- `paper-plugin.yml` (or `plugin.yml`) — name, main class, API version, commands and permissions.
- The main class — enables the plugin, registers commands and listeners, loads config.
- Command classes — one per command, each checking permission before doing anything.
- Listener classes — join/quit, death, teleport and other events.
- `config.yml` and `messages.yml` — every tunable number and every player-facing string.
- A README with build and install steps.

Open `config.yml` first. If a value you care about is not in there, it is hard-coded somewhere, and you will be asking for a rebuild to change a cooldown from 5 to 3 seconds.

## Test on a throwaway server

Never test a fresh jar on your live server. Run a local Paper server with the same version, drop the jar in `plugins/`, and watch the console on startup. Then test like a player who is trying to break it:

1. Run every command with no arguments, wrong arguments, and as a player without permission.
2. Restart the server and confirm data (homes, balances, claims) survives.
3. Check the console for stack traces after each test, not just at the end.
4. Try the edge cases from your brief: the home limit, the blocked world, the warm-up moving-cancel.

When something fails, copy the exact console error back into the builder. "It doesn't work" gives the auto-fix loop nothing; a stack trace with a line number gives it everything.

## The five errors everyone hits first

- **Invalid plugin.yml** — usually a tab character or a missing field. YAML hates tabs.
- **Class not found on enable** — the main class path in `paper-plugin.yml` does not match the actual package.
- **Command does nothing** — the command is declared but never registered, or registered under a different name.
- **NullPointerException in a listener** — an event fired before config finished loading, or a player who logged out mid-teleport.
- **Works on 1.20, breaks on 1.21** — an API method was renamed or removed. This is why the brief names your version.

## Ship it like you mean it

Once the test server is happy, version the jar (`homes-1.0.0.jar`), keep the generated source somewhere safe, and write down your config changes. The next feature request — "add `/home` invites" — is a small edit on a known codebase instead of a fresh gamble.

Describe it clearly, review the plan, test on a throwaway server. That loop is the whole skill, and it works for Discord bots and web apps exactly the same way.
