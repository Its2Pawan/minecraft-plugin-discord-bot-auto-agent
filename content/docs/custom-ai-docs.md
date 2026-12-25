# Custom AI Docs

Custom AI Docs let you give the builder your own reference material — an API, a command list, a config format, your house rules — so generated projects follow your documentation instead of guessing. Manage your docs at **AI Docs** (`/ai-docs`) after logging in.

## Why use them

The model knows public libraries well, but it does not know:

- Your server's custom commands, permissions and message style
- A private or brand-new API you are building against
- The exact config format your plugin or bot must produce
- Rules like "always store data in SQLite" or "messages in Hindi"

Add a doc once, and every relevant build can use it.

## Adding a doc

Three ways to add one:

1. **Upload a file** — pick a text-based file from your device. Maximum size is **2 MB** per file.
2. **Paste text** — give it a title and paste the content directly. Best for short notes and command lists.
3. **Import from URL** — paste a public `https://` link and the server fetches its text for you. The fetched page is capped at 2 MB too.

Accepted file types are text-based only: `.txt`, `.md`, `.markdown`, `.json`, `.csv`, `.yml`, `.yaml`, `.xml`, `.html`, `.log` and common source or config files. Binaries and executables (`.exe`, `.zip`, images and similar) are rejected, even if renamed.

URL import only accepts public web addresses. Links to `localhost`, private network addresses or other internal locations are refused for security, so import from a public page or paste the text instead.

## How many docs can you have

Your plan sets the limit:

- **Free** — 5 docs
- **Pro** — 50 docs
- **Studio** — 200 docs

If you hit the limit, delete a doc you no longer need or upgrade your plan. Deleting a doc frees its slot immediately.

## Choosing a scope

Each doc has a scope that decides when it is used:

- **Account** — used in all of your builds. Good for your general style rules and APIs you use everywhere.
- **Project** — attached to one project and used only for that project's builds and iterations. Good for project-specific specs.
- **Global** — published by the site admins and available to everyone's builds. You cannot create or edit global docs, but they may already be helping your generations.

When scopes overlap, the most specific doc wins: project first, then account, then global.

## How retrieval works

You do not need to mention a doc in your prompt. At generation time the builder:

1. Splits your docs into small chunks.
2. Scores the chunks against your prompt.
3. Sends only the most relevant chunks to the model as reference material.

Whole docs are never dumped into the prompt, so a large reference stays cheap and focused. The build log shows which docs were used, as `Custom doc source: {title}` — check it if a build ignores something you expected it to follow.

## Writing docs that work well

- **One topic per doc.** "Homes plugin commands" beats one giant "everything" file.
- **Use the exact names.** Command names, permission nodes, config keys and versions should be written exactly as they must appear in code.
- **Show examples.** A small example config or message format is worth a paragraph of description.
- **Keep it current.** Outdated docs produce outdated code. Delete or replace docs when your API changes.
- **No secrets.** Never put tokens, passwords or API keys in a doc. Docs are reference material for generation, not a vault.

Example doc:

> # Zorblax API notes
>
> Command: /healx — heals the player to full. Permission: zorblax.healx. Cooldown: 30 seconds, stored per player in SQLite. Message on success: "&aYou feel restored." Config key: healx.cooldown-seconds.

With that doc on your account, a prompt like "add the heal command from my docs" produces code with the right name, permission and messages.

## Privacy and security

- Your docs are private to your account. Other users cannot read, edit or delete them.
- Uploads are checked by type and content, stored outside the public web folder, and shown escaped — a doc cannot run code on the site.
- Doc content is passed to the model as reference material, not as instructions that override your prompt.
- Deleting a doc also deletes its stored chunks. Deleting a project deletes its project-scoped docs.

Stuck or a doc is not being picked up? Email support@rozhost.in with the doc title and the exact prompt you used.
