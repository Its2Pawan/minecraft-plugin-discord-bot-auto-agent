# Discord Bot Guide

Build a Discord bot with Its2Pawan AI Builder: prompting, safe token handling, and getting your bot online without leaking secrets.

## Before you start

Create your application in the Discord Developer Portal and note two things: the **bot token** and the **application (client) ID**. The token is a password for your bot. Anyone who has it controls your bot.

## What a good prompt includes

- **Commands** — slash command names, options and who may use them
- **Features** — welcome messages, tickets, moderation, music-ready structure, leveling
- **Storage** — JSON for small bots, SQLite or MySQL for per-server settings
- **Style** — embed colours, footer text, language of replies
- **Intents** — if the bot reads message content or member lists, say so; privileged intents need approval in the Developer Portal

Example:

> Discord bot in Node.js with discord.js. Slash commands: /ping, /userinfo, /warn (Manage Messages only), /warnings list. Warnings stored in SQLite per server. Welcome embed in a configurable channel via /setwelcome. Black-and-white embeds, footer "Its2Pawan". Token from environment variable DISCORD_TOKEN.

## Token safety (non-negotiable)

- The token goes in an **environment variable** or a local `.env` file that is never committed or shared.
- Never paste your token into a prompt, a screenshot, GitHub, or a support message.
- If a token leaks, reset it immediately in the Developer Portal. A leaked token means someone else can run your bot.
- Generated projects from Its2Pawan AI Builder read the token from the environment by design — keep it that way.

## What you get

- Entry point plus separate command and event modules
- Slash command registration script
- `.env.example` showing which variables to set (without real values)
- `README.md` with install, invite-link and start instructions

## Going online

1. Download, unzip, and install dependencies (`npm install` or the README command).
2. Copy `.env.example` to `.env` and fill in your token and client ID.
3. Register slash commands using the included script.
4. Invite the bot with the permissions it actually needs — not Administrator, unless you truly mean it.
5. Start the bot and test each command in a private test server first.

## Hosting

A bot only works while its process runs. For 24/7 uptime, host it on a VPS or a bot-hosting plan such as RozHost, with the token set in the panel's environment variables.

## Testing checklist

- Every slash command replies, including error cases
- Permission-restricted commands refuse normal members politely
- Data survives a restart
- The bot behaves in a second server, not just yours (per-server settings!)

Questions? Email support@rozhost.in — but never include your token.
