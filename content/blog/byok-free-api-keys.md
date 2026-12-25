---
title: BYOK Explained — Build with Your Own Free API Keys
description: Bring Your Own Key means your AI usage runs on your provider account, often on a free tier. Here is how BYOK works, where free keys come from, and how to keep them safe.
tags: byok, ai, credits
date: 2026-12-22
---

BYOK stands for **Bring Your Own Key**. Instead of every build running on the platform's AI account, you connect an API key from your own account with an AI provider, and your builds run on that. Its2Pawan AI Builder supports BYOK because it is simply the fairest way to price building: you pay your provider's actual cost — which, on a free tier, is often zero.

## Why BYOK is worth it

- **Free tiers become yours.** Most AI providers give new accounts free credits or a free daily allowance. With BYOK, that allowance powers your builds instead of sitting unused.
- **You see the real cost.** Your provider dashboard shows exactly what each build consumed. No mystery pricing, no inflated per-build fees.
- **You pick the model.** Prefer a specific model for code quality, speed or context length? Your key, your choice.
- **No lock-in.** Your provider account, usage history and billing stay yours, independent of any builder platform.

Platform credits still exist for people who do not want to manage a key at all — but if you build often, BYOK is usually cheaper.

## Where free keys come from

Sign up directly with an AI provider, open its developer console, and create an API key. A few habits make this painless:

1. Create the key in a **separate project** inside the provider console, named something like `its2pawan-builder`. Usage and limits stay isolated from your other work.
2. Set a **spend limit or budget alert** on that project, even on a free tier. If anything ever goes wrong, the limit is your safety net.
3. Copy the key once, at creation. Most providers will never show it again — if you lose it, create a new one and delete the old.

Free tiers come with rate limits: a cap on requests per minute or per day. A big multi-file build makes several model calls, so a free key may occasionally need a short wait between builds. That is the provider's limit, not a bug — the builder will tell you when it happens.

## Keep the key safe

An API key is a password that spends money. Treat it like one:

- **Never paste a key into a public place** — Discord servers, GitHub repos, screenshots, or chat with strangers. Bots scan public repos for keys within minutes.
- **Never commit a key to git**, even a private repo. Use environment variables or the platform's key settings, which store it server-side.
- **Rotate on suspicion.** If a key might have leaked, delete it in the provider console and create a new one. Rotation takes a minute; a leaked key can drain a balance overnight.
- **One key per service.** If you revoke the builder's key, nothing else breaks, and the provider's usage page tells you exactly which service spent what.

Its2Pawan AI Builder only uses your key to make model calls for your own builds. It is never shown back in full, never shared with other users, and you can remove it at any time — removing it immediately stops BYOK builds until you add another key or use credits.

## BYOK or credits?

Use credits when you want zero setup: buy a pack, build immediately, done. Use BYOK when you build regularly, already have a provider account, or want a specific model. Many builders do both — credits as a fallback for the day the free tier runs dry, BYOK for everyday work.

Either way, the rule is the same: the key is yours, the limits are yours, and the projects you build are yours.
