-- Its2Pawan AI Builder — database schema (SQLite, PHP 8.1+ / PDO)
-- ---------------------------------------------------------------------------
-- This file is the single source of truth for the schema. src/db.php runs it
-- on every bootstrap (all statements are idempotent: IF NOT EXISTS), then
-- seeds the plans table when it is empty.
--
-- MySQL / MariaDB hosting note:
--   The table and column names below are kept MySQL-compatible on purpose so
--   a future DB_DRIVER=mysql can reuse the same shape. A MySQL port only has
--   to translate the SQLite-isms: PRAGMA, AUTOINCREMENT -> AUTO_INCREMENT,
--   TEXT timestamps with DEFAULT (datetime('now')) -> DATETIME DEFAULT
--   CURRENT_TIMESTAMP, and INTEGER PRIMARY KEY -> BIGINT UNSIGNED.
--   Until that driver lands, DB_DRIVER must stay "sqlite".
-- ---------------------------------------------------------------------------

PRAGMA foreign_keys = ON;

-- --------------------------------------------------------------------- users
CREATE TABLE IF NOT EXISTS users (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    email         TEXT    NOT NULL UNIQUE,
    username      TEXT    NOT NULL UNIQUE,
    password_hash TEXT    NOT NULL,
    role          TEXT    NOT NULL DEFAULT 'user'
                          CHECK (role IN ('user', 'admin')),
    credits       INTEGER NOT NULL DEFAULT 100 CHECK (credits >= 0),
    created_at    TEXT    NOT NULL DEFAULT (datetime('now'))
);
CREATE UNIQUE INDEX IF NOT EXISTS idx_users_email    ON users (email);
CREATE UNIQUE INDEX IF NOT EXISTS idx_users_username ON users (username);
CREATE INDEX        IF NOT EXISTS idx_users_role     ON users (role);

-- ------------------------------------------------------------------ projects
CREATE TABLE IF NOT EXISTS projects (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id    INTEGER NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    name       TEXT    NOT NULL,
    type       TEXT    NOT NULL DEFAULT 'website',
    prompt     TEXT    NOT NULL DEFAULT '',
    mode       TEXT    NOT NULL DEFAULT 'standard',
    status     TEXT    NOT NULL DEFAULT 'draft',
    log        TEXT    NOT NULL DEFAULT '',
    created_at TEXT    NOT NULL DEFAULT (datetime('now')),
    updated_at TEXT    NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX IF NOT EXISTS idx_projects_user_created ON projects (user_id, created_at);
CREATE INDEX IF NOT EXISTS idx_projects_user_status  ON projects (user_id, status);
CREATE INDEX IF NOT EXISTS idx_projects_status       ON projects (status);
CREATE INDEX IF NOT EXISTS idx_projects_created_at   ON projects (created_at);

-- -------------------------------------------------------------------- builds
-- One row per builder run (generate / fix / rebuild) for a project.
CREATE TABLE IF NOT EXISTS builds (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id INTEGER NOT NULL REFERENCES projects (id) ON DELETE CASCADE,
    mode       TEXT    NOT NULL DEFAULT 'standard',
    status     TEXT    NOT NULL DEFAULT 'queued',
    log        TEXT    NOT NULL DEFAULT '',
    created_at TEXT    NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX IF NOT EXISTS idx_builds_project_created ON builds (project_id, created_at);
CREATE INDEX IF NOT EXISTS idx_builds_status          ON builds (status);

-- --------------------------------------------------------------- checkpoints
CREATE TABLE IF NOT EXISTS checkpoints (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id INTEGER NOT NULL REFERENCES projects (id) ON DELETE CASCADE,
    label      TEXT    NOT NULL DEFAULT '',
    created_at TEXT    NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX IF NOT EXISTS idx_checkpoints_project_created
    ON checkpoints (project_id, created_at);

-- --------------------------------------------------------- credit transactions
CREATE TABLE IF NOT EXISTS credit_transactions (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id    INTEGER NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    amount     INTEGER NOT NULL,
    reason     TEXT    NOT NULL DEFAULT '',
    created_at TEXT    NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX IF NOT EXISTS idx_credit_tx_user_created
    ON credit_transactions (user_id, created_at);

-- ------------------------------------------------------------ contact messages
CREATE TABLE IF NOT EXISTS contact_messages (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    name       TEXT NOT NULL,
    email      TEXT NOT NULL,
    subject    TEXT NOT NULL DEFAULT '',
    message    TEXT NOT NULL,
    status     TEXT NOT NULL DEFAULT 'new'
                    CHECK (status IN ('new', 'read', 'replied', 'archived')),
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX IF NOT EXISTS idx_contact_status_created
    ON contact_messages (status, created_at);
CREATE INDEX IF NOT EXISTS idx_contact_created_at ON contact_messages (created_at);

-- --------------------------------------------------------------------- plans
-- price is stored as a plain number in the site's display currency (INR by
-- default in the seed data); features is a JSON array of strings.
CREATE TABLE IF NOT EXISTS plans (
    id       INTEGER PRIMARY KEY AUTOINCREMENT,
    slug     TEXT    NOT NULL UNIQUE,
    name     TEXT    NOT NULL,
    price    REAL    NOT NULL DEFAULT 0,
    credits  INTEGER NOT NULL DEFAULT 0,
    features TEXT    NOT NULL DEFAULT '[]',
    sort     INTEGER NOT NULL DEFAULT 0
);
CREATE UNIQUE INDEX IF NOT EXISTS idx_plans_slug ON plans (slug);
CREATE INDEX        IF NOT EXISTS idx_plans_sort ON plans (sort);

-- ------------------------------------------------------------- password resets
-- Only the SHA-256 hash of the reset token is stored, never the raw token.
CREATE TABLE IF NOT EXISTS password_resets (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id    INTEGER NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    token_hash TEXT    NOT NULL,
    expires_at TEXT    NOT NULL,
    used_at    TEXT    NULL
);
CREATE INDEX IF NOT EXISTS idx_password_resets_token_hash ON password_resets (token_hash);
CREATE INDEX IF NOT EXISTS idx_password_resets_expires_at ON password_resets (expires_at);
CREATE INDEX IF NOT EXISTS idx_password_resets_user       ON password_resets (user_id);

-- ---------------------------------------------------------------------- docs
-- DB-backed documentation pages served at /docs/{slug} (Markdown source in
-- body_md, rendered through src/markdown.php markdown_to_html()).
CREATE TABLE IF NOT EXISTS docs (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    slug       TEXT NOT NULL UNIQUE,
    title      TEXT NOT NULL,
    body_md    TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE UNIQUE INDEX IF NOT EXISTS idx_docs_slug ON docs (slug);

-- ------------------------------------------------------------------ attempts
-- Fixed-window rate limiting buckets used by rate_limit() in src/helpers.php.
-- window_start is a Unix epoch (seconds).
CREATE TABLE IF NOT EXISTS attempts (
    key          TEXT    PRIMARY KEY,
    count        INTEGER NOT NULL DEFAULT 0,
    window_start INTEGER NOT NULL
);

-- ------------------------------------------------------------------ sessions
-- Optional / reserved: the app currently uses PHP native sessions (httponly,
-- SameSite=Lax cookie, see src/bootstrap.php). This table exists so a future
-- DB-backed session handler (needed for multi-server / MySQL hosting) has a
-- home without another migration.
CREATE TABLE IF NOT EXISTS sessions (
    id            TEXT    PRIMARY KEY,
    user_id       INTEGER NULL REFERENCES users (id) ON DELETE SET NULL,
    payload       TEXT    NOT NULL DEFAULT '',
    last_activity INTEGER NOT NULL DEFAULT 0
);
CREATE INDEX IF NOT EXISTS idx_sessions_user          ON sessions (user_id);
CREATE INDEX IF NOT EXISTS idx_sessions_last_activity ON sessions (last_activity);

-- ------------------------------------------------------------------ settings
-- Simple key/value store for admin-editable site settings (gateway toggles,
-- credit pack prices, announcements, ...). Values are plain text; JSON-encode
-- structured values at the call site.
CREATE TABLE IF NOT EXISTS settings (
    key   TEXT PRIMARY KEY,
    value TEXT NOT NULL DEFAULT ''
);

-- ------------------------------------------------------------------ payments
-- One row per checkout attempt. amount_minor is the amount in the currency's
-- smallest unit (paise for INR, cents for USD) so money never touches floats.
-- credits is the credit amount granted when the payment succeeds.
-- status: created | pending | paid | failed | refunded | cancelled
-- gateway: razorpay | stripe | adyen | famgateway | manual
CREATE TABLE IF NOT EXISTS payments (
    id                INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id           INTEGER NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    plan_slug         TEXT    NOT NULL DEFAULT '',
    amount_minor      INTEGER NOT NULL DEFAULT 0 CHECK (amount_minor >= 0),
    currency          TEXT    NOT NULL DEFAULT 'INR',
    gateway           TEXT    NOT NULL DEFAULT '',
    provider_order_id TEXT    NOT NULL DEFAULT '',
    status            TEXT    NOT NULL DEFAULT 'created'
                              CHECK (status IN ('created', 'pending', 'paid',
                                                'failed', 'refunded', 'cancelled')),
    credits           INTEGER NOT NULL DEFAULT 0,
    created_at        TEXT    NOT NULL DEFAULT (datetime('now')),
    updated_at        TEXT    NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX IF NOT EXISTS idx_payments_user_created ON payments (user_id, created_at);
CREATE INDEX IF NOT EXISTS idx_payments_status       ON payments (status);
CREATE INDEX IF NOT EXISTS idx_payments_provider_order
    ON payments (provider_order_id);


-- BYOK providers + user keys (encrypted, never plaintext)
CREATE TABLE IF NOT EXISTS providers (id INTEGER PRIMARY KEY AUTOINCREMENT, slug TEXT NOT NULL UNIQUE, name TEXT NOT NULL, tier TEXT NOT NULL, base_url TEXT, adapter TEXT, models_json TEXT, free_note TEXT, signup_url TEXT, enabled INTEGER NOT NULL DEFAULT 1);
CREATE INDEX IF NOT EXISTS idx_providers_tier ON providers(tier, enabled);
CREATE TABLE IF NOT EXISTS user_api_keys (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, provider_slug TEXT NOT NULL, base_url TEXT, model TEXT, key_encrypted TEXT NOT NULL, key_last4 TEXT, is_default INTEGER NOT NULL DEFAULT 0, created_at TEXT, updated_at TEXT);
CREATE INDEX IF NOT EXISTS idx_user_api_keys_user ON user_api_keys(user_id, is_default);
-- Tags
CREATE TABLE IF NOT EXISTS tags (id INTEGER PRIMARY KEY AUTOINCREMENT, slug TEXT NOT NULL UNIQUE, name TEXT NOT NULL, created_at TEXT);
CREATE TABLE IF NOT EXISTS project_tags (project_id INTEGER NOT NULL, tag_id INTEGER NOT NULL, PRIMARY KEY(project_id, tag_id));
CREATE TABLE IF NOT EXISTS doc_tags (doc_slug TEXT NOT NULL, tag_id INTEGER NOT NULL, PRIMARY KEY(doc_slug, tag_id));
CREATE TABLE IF NOT EXISTS blog_tags (blog_slug TEXT NOT NULL, tag_id INTEGER NOT NULL, PRIMARY KEY(blog_slug, tag_id));
CREATE INDEX IF NOT EXISTS idx_project_tags_tag ON project_tags(tag_id);
CREATE INDEX IF NOT EXISTS idx_doc_tags_tag ON doc_tags(tag_id);
CREATE INDEX IF NOT EXISTS idx_blog_tags_tag ON blog_tags(tag_id);
-- Security + traffic
CREATE TABLE IF NOT EXISTS attack_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, ip_hash TEXT, ip_masked TEXT, user_id INTEGER, type TEXT, path TEXT, detail TEXT, created_at TEXT);
CREATE INDEX IF NOT EXISTS idx_attack_logs_type_created ON attack_logs(type, created_at);
CREATE INDEX IF NOT EXISTS idx_attack_logs_ip ON attack_logs(ip_hash, created_at);
CREATE TABLE IF NOT EXISTS blocked_ips (id INTEGER PRIMARY KEY AUTOINCREMENT, ip_hash TEXT NOT NULL UNIQUE, ip_masked TEXT, reason TEXT, blocked_until TEXT, created_at TEXT);
CREATE TABLE IF NOT EXISTS login_attempts_log (id INTEGER PRIMARY KEY AUTOINCREMENT, ip_hash TEXT, ip_masked TEXT, user_id INTEGER, email_hash TEXT, success INTEGER, created_at TEXT);
CREATE INDEX IF NOT EXISTS idx_login_attempts_created ON login_attempts_log(created_at, success);
CREATE TABLE IF NOT EXISTS traffic_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, path TEXT, referrer TEXT, visitor_hash TEXT, device TEXT, browser TEXT, country TEXT DEFAULT 'unknown', created_at TEXT);
CREATE INDEX IF NOT EXISTS idx_traffic_created ON traffic_logs(created_at);
CREATE INDEX IF NOT EXISTS idx_traffic_path_created ON traffic_logs(path, created_at);
CREATE INDEX IF NOT EXISTS idx_traffic_visitor ON traffic_logs(visitor_hash, created_at);

-- ------------------------------------------------------------ custom AI docs
-- User/admin reference docs for AI generation (src/ai_docs.php).
-- scope: user (owner only) | project (one owned project) | global (admin).
-- source_type: upload | paste | url | admin. Extracted plain text lives in
-- storage/docs/{user_id}/{id}.txt (global: storage/docs/global/{id}.txt);
-- stored_path holds that relative path. ai_doc_chunks holds the chunked
-- text used for retrieval. The optional FTS5 index (ai_doc_chunks_fts) is
-- created from PHP in ai_docs_ensure_schema() inside try/catch, NOT here,
-- so SQLite builds without FTS5 can still run this schema (retrieval then
-- falls back to LIKE + PHP scoring).
CREATE TABLE IF NOT EXISTS ai_docs (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id       INTEGER NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    project_id    INTEGER NULL REFERENCES projects (id) ON DELETE CASCADE,
    title         TEXT    NOT NULL DEFAULT '',
    tags          TEXT    NOT NULL DEFAULT '',
    scope         TEXT    NOT NULL DEFAULT 'user'
                          CHECK (scope IN ('user', 'project', 'global')),
    source_type   TEXT    NOT NULL DEFAULT 'paste'
                          CHECK (source_type IN ('upload', 'paste', 'url', 'admin')),
    original_name TEXT    NOT NULL DEFAULT '',
    stored_path   TEXT    NOT NULL DEFAULT '',
    mime          TEXT    NOT NULL DEFAULT '',
    size_bytes    INTEGER NOT NULL DEFAULT 0,
    char_count    INTEGER NOT NULL DEFAULT 0,
    enabled       INTEGER NOT NULL DEFAULT 1,
    created_at    TEXT    NOT NULL DEFAULT (datetime('now')),
    updated_at    TEXT    NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX IF NOT EXISTS idx_ai_docs_user_enabled_created
    ON ai_docs (user_id, enabled, created_at);
CREATE INDEX IF NOT EXISTS idx_ai_docs_project_enabled
    ON ai_docs (project_id, enabled);
CREATE INDEX IF NOT EXISTS idx_ai_docs_scope_enabled
    ON ai_docs (scope, enabled);

CREATE TABLE IF NOT EXISTS ai_doc_chunks (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    doc_id      INTEGER NOT NULL REFERENCES ai_docs (id) ON DELETE CASCADE,
    chunk_index INTEGER NOT NULL DEFAULT 0,
    content     TEXT    NOT NULL DEFAULT '',
    char_count  INTEGER NOT NULL DEFAULT 0,
    created_at  TEXT    NOT NULL DEFAULT (datetime('now')),
    UNIQUE (doc_id, chunk_index)
);
CREATE INDEX IF NOT EXISTS idx_ai_doc_chunks_doc_index
    ON ai_doc_chunks (doc_id, chunk_index);
