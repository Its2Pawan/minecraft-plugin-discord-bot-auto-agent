# Paper Plugin Guide

Build a Minecraft Paper plugin with Its2Pawan AI Builder: what to put in the prompt, what you get back, and how to test it on your server.

## What a good prompt includes

- **Minecraft / Paper version** — for example 1.21.x. APIs change between versions, so this matters.
- **Commands** — exact names, arguments and who can run them (permission nodes).
- **Behaviour rules** — cooldowns, warmups, limits, what cancels what.
- **Storage** — YAML for small data, SQLite for player data, MySQL if you run a network.
- **Messages** — every player-facing message should live in `config.yml` so you can edit text and colours without recompiling.
- **Integrations** — Vault for economy, PlaceholderAPI, LuckPerms, if you use them.

Example:

> Paper 1.21 plugin "ServerHomes". /sethome <name>, /home <name>, /delhome <name>, /homes list. Permission serverhomes.use, default true; serverhomes.admin bypasses limits. Max 3 homes, 3-second warmup cancelled by movement or damage, 60-second cooldown. SQLite storage. All messages in config.yml with & colour codes. Tab-complete home names.

## What you get

A standard Maven/Gradle project layout:

- `plugin.yml` with commands and permissions declared
- Main class plus separate command, listener and storage classes
- `config.yml` with editable messages and settings
- `README.md` with build and install steps

## Build and install

1. Download and unzip the project.
2. Build the jar using the command in the README (for example `mvn package`).
3. Stop your server, copy the jar into the `plugins` folder, start the server.
4. Check the console for enable errors, then test each command in game.

## Testing checklist

- Run every command as a normal player and as an operator.
- Test permission-denied cases, not just the happy path.
- Restart the server and confirm data survives (homes, balances, settings).
- Edit a message in `config.yml`, reload, and confirm the change appears.
- Watch the console while testing — stack traces tell you exactly which line failed.

## Common fixes

- **Plugin does not enable:** check the Paper version in `plugin.yml` (`api-version`) matches your server.
- **Command unknown:** the command must be declared in `plugin.yml` and registered in the main class.
- **Data lost on restart:** you are probably using in-memory storage; ask for SQLite and a save-on-disable step.
- **Colours show as raw codes:** messages need colour-code translation; ask the builder to route all messages through one helper.

## Iterating

Ask for one change at a time and name the file or command it touches: "Add a /back command that returns to the death location, permission serverhomes.back, 5-minute cooldown." Small, precise iterations keep the project stable.

Need help? Email support@rozhost.in with your server version and the full console error.
