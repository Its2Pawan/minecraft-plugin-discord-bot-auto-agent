---
title: Discord Components V2 — Build Bot Messages That Look Like Apps
description: Containers, text displays, sections and media galleries: how Discord's Components V2 replaces embed-and-button soup with real layouts, and how to prompt for them.
tags: discord-bot, ai
date: 2026-12-24
---

For years, a "rich" Discord bot message meant an embed with a few buttons bolted underneath. It worked, but every bot looked the same, text and controls lived in different worlds, and anything resembling a layout was a hack with fields and blank lines.

Components V2 fixes that. A message becomes a tree of layout components — containers that group content, text displays that render Markdown anywhere, sections that put text beside a thumbnail or button, separators, media galleries, and action rows that can live *inside* the container instead of below it. If you build Discord bots, this is the single biggest UI upgrade Discord has shipped.

## The pieces you will actually use

- **Container** — the card. It has an optional accent colour bar and holds other components. One message can carry several containers, so a music bot can show "now playing" and "up next" as two clean cards.
- **Text Display** — Markdown text anywhere in the layout, not just in an embed description. Headings, bold, code, mentions — all of it.
- **Section** — one to three text displays with an accessory on the right: a thumbnail image or a button. Perfect for a profile card or a track row with a "play" button.
- **Separator** — a divider line, with optional spacing. Small component, huge readability win.
- **Media Gallery** — one or more images in a grid, inside the layout instead of as loose attachments.
- **Action Row** — buttons and select menus, now placeable between text blocks, so controls sit next to the thing they control.

One rule to remember: a Components V2 message cannot also use embeds or plain message content. It is components all the way down, and you opt in per message with the Components V2 flag. That constraint is what makes the layouts predictable.

## What changes when you build with it

A help command stops being a wall of embed fields and becomes a container with a heading, a separator, and a section per category — each with its own button. A now-playing message puts the track title, artist and progress in text displays, the artwork as a section thumbnail, and the pause/skip/queue buttons in an action row inside the same card. Error messages get a red-accented container that actually looks like an error, not a grey embed.

The practical details matter too:

- **Custom IDs still rule.** Buttons and menus report a `custom_id` when clicked. Name them like routes — `music:pause`, `help:category:moderation` — and your interaction handler stays readable as the bot grows.
- **Ephemeral replies pair well.** Settings panels and confirmations can be visible only to the user who clicked, which keeps channels clean.
- **Limits exist.** A message has a cap on total components and total text. Design for the common case, paginate the rest — a queue of 200 tracks needs pages, not a bigger container.

## Prompting for Components V2

When you describe a bot to Its2Pawan AI Builder, name the layout, not just the feature. Compare:

- Weak: "add a help command"
- Strong: "help command replies with a Components V2 container: heading, separator, one section per category with a button that opens that category ephemerally; accent colour black"

The strong version tells the generator which components to use, where controls live, and how interactions flow. The same applies to music cards, ticket panels, shop menus and moderation confirmations — describe the card, and the code follows.

## Start with one command

You do not need to rebuild a whole bot. Convert your most-seen message first — usually help or now-playing — ship it, and watch how much cleaner it reads next to the old embeds. Then convert the rest one command at a time. Components V2 rewards exactly that kind of incremental, layout-first thinking, and it is why every Discord bot we generate now starts from containers instead of embeds.
