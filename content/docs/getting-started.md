# Getting Started

Its2Pawan AI Builder turns a plain-language description into a complete, downloadable project. This guide walks through your first build from account to zip.

## 1. Create your account

Register with your email and a strong password. Your projects, credit balance and build history live on your dashboard. Never share your password — support will never ask for it.

## 2. Pick a project type

Choose what you are building:

- **Minecraft Paper plugin** — commands, listeners, config, storage
- **Discord bot** — slash commands, embeds, moderation
- **Website** — landing pages, portfolios, small business sites
- **API / backend** — REST endpoints, auth, database models
- **Tool / script** — CLI utilities and automation

## 3. Describe it like a brief, not a wish

Specific prompts build better projects. Include:

- The exact features and commands, with names
- Versions that matter (for example Minecraft 1.21, Node 20)
- Where data is stored (SQLite, YAML, MySQL, JSON)
- Messages, language and style preferences
- Limits: cooldowns, maximums, permissions

Weak prompt:

> make a homes plugin

Strong prompt:

> Paper plugin for Minecraft 1.21. Commands: /sethome, /home, /delhome. Max 3 homes per player, 3-second teleport warmup that cancels on movement, 60-second cooldown. Store homes in SQLite. Every message editable in config.yml with colour codes.

## 4. Approve the plan checkpoint

Before generation, the builder shows the proposed file list, features and assumptions. Read it. If something is wrong — a missing command, the wrong storage — correct it here. Plan edits are cheap; regenerating a finished project is not.

## 5. Generation and the auto-fix loop

Files are generated as one consistent project, then checked. If a syntax or build error appears, the auto-fix loop reads the error, patches the affected files and re-checks. If it cannot resolve something, it reports exactly what is blocked instead of silently shipping broken code.

## 6. Download and run

Download the zip and follow the included README. Typical next steps:

- Paper plugin: compile, drop the jar into your server `plugins` folder, restart
- Discord bot: set your token as an environment variable, install dependencies, start
- Website: upload the files to any static host or your RozHost plan

## 7. Iterate

Open the project and describe the change: "add a /back command" or "make the welcome message Hindi". Iterations edit your existing files instead of starting over.

## Tips

- One project, one job. Split unrelated features into separate builds.
- Paste exact error messages when asking for a fix — they are gold.
- Review generated code before production use. You own it, so you are responsible for it.
- Keep tokens and passwords out of prompts. Use environment variables.

Stuck at any step? Email support@rozhost.in with your project name and the exact error.
