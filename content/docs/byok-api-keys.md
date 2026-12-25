# BYOK: Bring Your Own API Key

BYOK lets you plug **your own AI provider API key** into Its2Pawan AI Builder.
Builds then run on your key instead of the site's key.

## Why BYOK is the best deal here

- **No site credits spent.** Your builds cost you whatever your provider
  charges — and many providers below charge nothing on their free tier.
- **No daily build limit.** The Free plan normally allows **1 successful
  build per day** on the site key (Pro: 20/day, Studio: unlimited). With
  your own key there is **no daily limit at all — no paid plan needed**.
- **Your choice of model.** Pick any provider/model you like, including
  local models (Ollama, LM Studio) for full privacy.

## Quick start (2 minutes)

1. Pick a provider from the catalog at **Settings → API Keys**
   (`/settings/api-keys`). Free starting points:
   - **Groq** — fast, generous free tier.
   - **Google Gemini (AI Studio)** — free tier, strong models.
   - **OpenRouter** — one key, hundreds of models, some marked `:free`.
   - **Cerebras / SambaNova / Mistral** — free tiers with rate limits.
   - **GitHub Models** — free with a GitHub account (use a personal access
     token as the key).
   - **Ollama / LM Studio** — 100% free and private on your own machine
     (only works when the site can reach your machine, e.g. self-hosted).
2. Click **Sign up** next to the provider, create an account, and create an
   API key in their console.
3. Back on `/settings/api-keys`, choose the provider, paste the key, check
   the model id, and click **Test before saving** — we make one real
   request to the provider to verify the key works.
4. Click **Save key**. That's it — new builds use your key by default.

## Base URL and model

- **Base URL** is pre-filled for most providers. A few are account-specific
  (Cloudflare Workers AI needs your account id, Azure OpenAI your resource
  name, Databricks your workspace URL, …). For those, paste the
  OpenAI-compatible base URL from the provider's console — the catalog note
  on the settings page explains what to paste.
- **Model** must be the exact model id from the provider (examples are
  pre-filled). The test button tells you if the model id was found in the
  provider's model list.
- You can save **multiple keys** (different providers/models) and switch the
  **default** any time. Edit or delete keys from the same page.

## How your key is stored

- Keys are encrypted at rest with **AES-256-GCM** (key derived from the
  server's `APP_KEY`). The database never contains your raw key.
- The UI only ever shows the **last 4 characters** (`••••••••wxyz`).
- Your key is used **only** to run your own builds and key tests. It is
  never logged, never shared, and deleting it removes the encrypted value
  from the database.
- Still, treat it like a password: use a key scoped to this use if your
  provider supports it, set spending limits in the provider console, and
  revoke the key there if you ever suspect a leak.

## Limits and billing — honest version

- "Free tier" always means **the provider's** free tier, with their rate
  limits. Free tiers change often; the provider's site is the source of
  truth, and the catalog notes are qualitative on purpose.
- If your provider key hits its rate limit or runs out of credit, builds
  using it will fail with the provider's error. Switch the default key,
  top up, or remove the key to fall back to the site key + credits.
- Paid providers (OpenAI, Anthropic, Perplexity, …) bill **you** directly.
  This site never sees your card and never charges you for BYOK usage.

## Troubleshooting

| Problem | Fix |
| --- | --- |
| "Rejected the key (HTTP 401/403)" | Key copied incompletely, revoked, or from a different provider. Re-copy from the provider console. |
| "HTTP 404 for the models list" | Base URL is wrong for this provider. Clear it to use the default, or paste the exact base from their docs. |
| "Could not reach …" (Ollama/LM Studio) | The local server isn't running, or this hosted site can't reach your machine. Local providers work when the site runs on your own machine/network. |
| "Model was not in the list" | The key works, but the model id is misspelled or not enabled on your account. Copy the exact id from the provider. |
| Builds still use credits | Make sure the key is saved **and** marked default, and the provider isn't disabled by the admin. |

## For admins

`/admin/providers` lists the full catalog (50+ providers) with
enable/disable toggles. Disabling a provider hides it from users and makes
builds skip saved keys for it; the encrypted keys stay stored until users
delete them. Server setup: set a long random `APP_KEY` in `.env` before
users save keys, and never change it afterwards (stored keys would become
undecryptable).
