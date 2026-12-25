<?php
/**
 * Its2Pawan AI Builder — custom AI docs (RAG-lite) core library.
 *
 * Users (and admins, for global docs) attach reference documents that the
 * builder retrieves from at generation time:
 *   - scopes:  'user'    — only the owner
 *              'project' — only inside one owned project
 *              'global'  — admin-published, visible to everyone
 *   - sources: 'upload' | 'paste' | 'url' | 'admin'
 *
 * Storage model:
 *   - Extracted plain text is written to storage/docs/{uid}/{id}.txt
 *     (global: storage/docs/global/{id}.txt). The original upload bytes are
 *     never kept, never executed, never included and never served directly;
 *     only the extracted text is stored, always with a .txt name.
 *   - ai_doc_chunks holds ~1200-char paragraph-aware chunks; an FTS5 index
 *     (ai_doc_chunks_fts) is used when the SQLite build supports it, with a
 *     LIKE + PHP scoring fallback otherwise.
 *
 * Security notes:
 *   - Upload validation is extension allowlist + size cap + finfo MIME
 *     allowlist + dangerous double-extension rejection. This is NOT virus
 *     scanning / antivirus — no such claim is made anywhere. Callers must
 *     still treat doc content as untrusted text (it is only ever used as
 *     AI reference context, escaped on output with e()).
 *   - Every filesystem path goes through ai_docs_safe_path(), which refuses
 *     anything outside STORAGE_PATH/docs (traversal, absolute paths, NUL
 *     bytes, symlinks pointing out).
 *   - ai_docs_fetch_url() is SSRF-guarded: http/https only, default ports
 *     only, no credentials in the URL, localhost/.local/.internal blocked,
 *     every resolved A/AAAA address must be a public IP (private, loopback,
 *     link-local, CGNAT, documentation and other reserved ranges blocked),
 *     redirects are followed manually (max 3) with the same validation on
 *     every hop, the validated IP is pinned via CURLOPT_RESOLVE when curl
 *     is available (DNS-rebinding defence), 10s total timeout, 2MB cap.
 *   - Retrieval enforces ownership in SQL: a project doc is only returned
 *     for a project the requesting user owns (or when explicitly selected
 *     and its project is owned by them).
 *
 * PHP 8.3, PDO SQLite, no Composer. Requires helpers.php (env/e/now),
 * db.php (db()) and optionally byok.php (user_plan_slug()).
 */

declare(strict_types=1);

/* ------------------------------------------------------------ small utils */

/** Absolute path of storage/docs, creating nothing. */
function ai_docs_storage_dir(): string
{
    $storage = defined('STORAGE_PATH')
        ? (string) STORAGE_PATH
        : dirname(__DIR__) . '/storage';
    return rtrim(str_replace('\\', '/', $storage), '/') . '/docs';
}

function ai_docs_now(): string
{
    return function_exists('now') ? now() : gmdate('Y-m-d H:i:s');
}

function ai_docs_mb_len(string $text): int
{
    return function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
}

function ai_docs_mb_sub(string $text, int $start, ?int $length = null): string
{
    if (function_exists('mb_substr')) {
        return mb_substr($text, $start, $length, 'UTF-8');
    }
    return $length === null ? substr($text, $start) : substr($text, $start, $length);
}

function ai_docs_lower(string $text): string
{
    return function_exists('mb_strtolower')
        ? mb_strtolower($text, 'UTF-8')
        : strtolower($text);
}

/** Does a table exist? (Defensive: minimal installs / tests.) */
function ai_docs_table_exists(string $table): bool
{
    try {
        $stmt = db()->prepare(
            "SELECT COUNT(*) FROM sqlite_master WHERE type IN ('table','view') AND name = ?"
        );
        $stmt->execute([$table]);
        return (int) $stmt->fetchColumn() > 0;
    } catch (Throwable) {
        return false;
    }
}

/** Cast a raw ai_docs row into stable types + is_global flag. */
function ai_docs_normalize_row(array $row): array
{
    $row['id'] = (int) ($row['id'] ?? 0);
    $row['user_id'] = (int) ($row['user_id'] ?? 0);
    $row['project_id'] = isset($row['project_id']) && $row['project_id'] !== null
        ? (int) $row['project_id'] : null;
    $row['enabled'] = (int) ($row['enabled'] ?? 1);
    $row['size_bytes'] = (int) ($row['size_bytes'] ?? 0);
    $row['char_count'] = (int) ($row['char_count'] ?? 0);
    if (isset($row['chunk_count'])) {
        $row['chunk_count'] = (int) $row['chunk_count'];
    }
    $row['scope'] = (string) ($row['scope'] ?? 'user');
    $row['is_global'] = $row['scope'] === 'global';
    return $row;
}

/** Escape a value for use inside a LIKE pattern (with ESCAPE '\'). */
function ai_docs_like_escape(string $value): string
{
    return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
}

/* ------------------------------------------------------------------ schema */

/**
 * Create ai_docs + ai_doc_chunks (+ indexes) when missing, and try to create
 * the FTS5 virtual table. FTS5 is optional: SQLite builds without it simply
 * fall back to LIKE retrieval, so creation failures are swallowed here and
 * reported via ai_docs_fts_available(). Idempotent; runs once per request.
 * The same tables/indexes are declared in database/schema.sql (FTS5 is
 * deliberately PHP-only so migrate_db() can never fail on FTS5-less builds).
 */
function ai_docs_ensure_schema(): void
{
    if (!empty($GLOBALS['_ai_docs_schema_done'])) {
        return;
    }
    $GLOBALS['_ai_docs_schema_done'] = true;

    $pdo = db();
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS ai_docs (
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
        )"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS ai_doc_chunks (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            doc_id      INTEGER NOT NULL REFERENCES ai_docs (id) ON DELETE CASCADE,
            chunk_index INTEGER NOT NULL DEFAULT 0,
            content     TEXT    NOT NULL DEFAULT '',
            char_count  INTEGER NOT NULL DEFAULT 0,
            created_at  TEXT    NOT NULL DEFAULT (datetime('now')),
            UNIQUE (doc_id, chunk_index)
        )"
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_ai_docs_user_enabled_created
                ON ai_docs (user_id, enabled, created_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_ai_docs_project_enabled
                ON ai_docs (project_id, enabled)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_ai_docs_scope_enabled
                ON ai_docs (scope, enabled)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_ai_doc_chunks_doc_index
                ON ai_doc_chunks (doc_id, chunk_index)');

    // FTS5 is a nice-to-have; never let it break the request.
    $GLOBALS['_ai_docs_fts_available'] = false;
    try {
        $pdo->exec(
            'CREATE VIRTUAL TABLE IF NOT EXISTS ai_doc_chunks_fts
             USING fts5(content, doc_id UNINDEXED, chunk_id UNINDEXED)'
        );
        $GLOBALS['_ai_docs_fts_available'] = ai_docs_table_exists('ai_doc_chunks_fts');
    } catch (Throwable) {
        $GLOBALS['_ai_docs_fts_available'] = false;
    }
}

/** True when the FTS5 index exists and can be used for retrieval. Cached. */
function ai_docs_fts_available(): bool
{
    if (!isset($GLOBALS['_ai_docs_fts_available'])) {
        ai_docs_ensure_schema();
    }
    return (bool) ($GLOBALS['_ai_docs_fts_available'] ?? false);
}


/**
 * Transaction helpers. PDO does not track transactions started with
 * exec('BEGIN IMMEDIATE'), so a depth counter prevents nested
 * ai_docs_create() -> ai_docs_index_doc() calls from trying to BEGIN twice.
 * ai_docs_tx_begin() returns true only for the outermost owner, which is
 * the only level allowed to COMMIT/ROLLBACK.
 */
function ai_docs_tx_begin(PDO $pdo): bool
{
    if (!empty($GLOBALS['_ai_docs_tx_depth'])) {
        $GLOBALS['_ai_docs_tx_depth']++;
        return false;
    }
    if ($pdo->inTransaction()) {
        return false; // caller's transaction: never commit/rollback it
    }
    $pdo->exec('BEGIN IMMEDIATE');
    $GLOBALS['_ai_docs_tx_depth'] = 1;
    return true;
}

function ai_docs_tx_commit(PDO $pdo, bool $own): void
{
    if ($own) {
        $pdo->exec('COMMIT');
        $GLOBALS['_ai_docs_tx_depth'] = 0;
    } elseif (!empty($GLOBALS['_ai_docs_tx_depth'])) {
        $GLOBALS['_ai_docs_tx_depth']--;
    }
}

function ai_docs_tx_rollback(PDO $pdo, bool $own): void
{
    if ($own) {
        try {
            $pdo->exec('ROLLBACK');
        } finally {
            $GLOBALS['_ai_docs_tx_depth'] = 0;
        }
    } elseif (!empty($GLOBALS['_ai_docs_tx_depth'])) {
        $GLOBALS['_ai_docs_tx_depth']--;
    }
}

/* ------------------------------------------------------------------- quota */

/** Max docs per plan slug. Unknown plans get the free quota. */
function ai_docs_quota_for_plan(string $plan): int
{
    return match (strtolower(trim($plan))) {
        'studio' => 200,
        'pro'    => 50,
        default  => 5, // free + anything unknown
    };
}

/** Doc quota for a user, via user_plan_slug() from byok.php when present. */
function ai_docs_user_quota(int $uid): int
{
    $plan = 'free';
    if ($uid > 0 && function_exists('user_plan_slug')) {
        try {
            $plan = (string) user_plan_slug($uid);
        } catch (Throwable) {
            $plan = 'free'; // never block doc listing on plan lookup failure
        }
    }
    return ai_docs_quota_for_plan($plan);
}

/** How many quota-counting docs a user owns (global docs do not count). */
function ai_docs_count_user(int $uid): int
{
    ai_docs_ensure_schema();
    $stmt = db()->prepare(
        "SELECT COUNT(*) FROM ai_docs WHERE user_id = ? AND scope != 'global'"
    );
    $stmt->execute([$uid]);
    return (int) $stmt->fetchColumn();
}

/* --------------------------------------------------------- upload handling */

/** @return string[] allowed upload extensions (lowercase, no dot) */
function ai_docs_allowed_extensions(): array
{
    return ['md', 'markdown', 'txt', 'json', 'yml', 'yaml',
            'java', 'js', 'ts', 'py', 'php', 'pdf'];
}

/** Max upload / extracted-content size: 2MB. */
function ai_docs_max_bytes(): int
{
    return 2 * 1024 * 1024;
}

/**
 * Validate one $_FILES entry for a doc upload.
 *
 * Checks, in order: upload error code, real uploaded file (outside CLI),
 * size (non-empty, <= 2MB), sanitized basename, extension allowlist,
 * dangerous double extensions (e.g. notes.php.txt, file.php.exe), and the
 * finfo MIME type when available — text/*, application/json and
 * application/pdf are allowed, plus application/octet-stream only for code
 * extensions (finfo often reports code files that way). PDFs must really
 * look like PDFs (%PDF- magic + application/pdf).
 *
 * This is format validation only, NOT virus scanning.
 *
 * @param array $file $_FILES-shaped: name, tmp_name, error, size, type
 * @return array{ok:bool,error:?string,ext:string,mime:string}
 */
function ai_docs_validate_upload(array $file): array
{
    $fail = static fn(string $error, string $ext = '', string $mime = ''): array => [
        'ok' => false, 'error' => $error, 'ext' => $ext, 'mime' => $mime,
    ];

    $errorCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($errorCode !== UPLOAD_ERR_OK) {
        $message = match ($errorCode) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE =>
                'That file is too large. Docs can be at most 2MB.',
            UPLOAD_ERR_PARTIAL => 'The upload was interrupted. Please try again.',
            UPLOAD_ERR_NO_FILE => 'Please choose a file to upload.',
            default => 'The upload failed. Please try again.',
        };
        return $fail($message);
    }

    $tmpName = (string) ($file['tmp_name'] ?? '');
    // In a real request the temp file must be a genuine HTTP upload; CLI
    // tests pass plain temp files, so the check is SAPI-gated.
    if (PHP_SAPI !== 'cli' && ($tmpName === '' || !is_uploaded_file($tmpName))) {
        return $fail('The upload failed. Please try again.');
    }
    if ($tmpName === '' || !is_file($tmpName)) {
        return $fail('The upload failed. Please try again.');
    }

    $size = (int) ($file['size'] ?? 0);
    $actualSize = (int) (filesize($tmpName) ?: 0);
    if ($actualSize > 0) {
        $size = $actualSize; // trust the bytes on disk, not the client claim
    }
    if ($size <= 0) {
        return $fail('That file is empty.');
    }
    if ($size > ai_docs_max_bytes()) {
        return $fail('That file is too large. Docs can be at most 2MB.');
    }

    // Sanitize the client filename: strip any directory traversal, NUL
    // bytes and control characters. Only the basename is ever kept.
    $rawName = str_replace("\0", '', (string) ($file['name'] ?? ''));
    $name = basename(str_replace('\\', '/', $rawName));
    $name = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $name));
    if ($name === '' || str_starts_with($name, '.')) {
        return $fail('That filename is not allowed.');
    }

    $parts = explode('.', $name);
    if (count($parts) < 2) {
        return $fail('That file type is not allowed. Allowed: '
            . implode(', ', ai_docs_allowed_extensions()) . '.');
    }
    $ext = strtolower((string) end($parts));
    if (!in_array($ext, ai_docs_allowed_extensions(), true)) {
        return $fail('That file type is not allowed. Allowed: '
            . implode(', ', ai_docs_allowed_extensions()) . '.', $ext);
    }

    // Dangerous double extensions: notes.php.txt / shell.exe.md style tricks
    // are rejected even though we only ever store extracted .txt text.
    if (count($parts) > 2) {
        $dangerous = ['php', 'phtml', 'phar', 'cgi', 'pl', 'asp', 'aspx',
                      'jsp', 'exe', 'dll', 'scr', 'com', 'msi', 'bat', 'cmd',
                      'ps1', 'vbs', 'wsf', 'hta', 'jar', 'sh', 'bash', 'zsh'];
        foreach (array_slice($parts, 1, -1) as $middle) {
            if (in_array(strtolower($middle), $dangerous, true)) {
                return $fail('That filename is not allowed.', $ext);
            }
        }
    }

    // MIME via finfo when available; the client-sent type is never trusted.
    $mime = '';
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo !== false) {
            $detected = finfo_file($finfo, $tmpName);
            if (is_string($detected)) {
                $mime = strtolower(trim(explode(';', $detected)[0]));
            }
        }
    }

    if ($mime !== '') {
        $codeExts = ['java', 'js', 'ts', 'py', 'php', 'json', 'yml', 'yaml'];
        $mimeOk = str_starts_with($mime, 'text/')
            || $mime === 'application/json'
            || $mime === 'application/javascript'
            || $mime === 'application/x-javascript'
            || $mime === 'application/x-php'
            || $mime === 'application/x-yaml'
            || $mime === 'application/yaml'
            || ($mime === 'application/octet-stream' && in_array($ext, $codeExts, true))
            || ($mime === 'application/pdf' && $ext === 'pdf');
        if ($ext === 'pdf' && $mime !== 'application/pdf') {
            $mimeOk = false;
        }
        if (!$mimeOk) {
            return $fail('That file does not look like a '
                . strtoupper($ext) . ' document.', $ext, $mime);
        }
    }

    // Magic-byte sanity: PDFs must start with %PDF-; executables never pass.
    $head = (string) file_get_contents($tmpName, false, null, 0, 8);
    if ($ext === 'pdf' && !str_starts_with($head, '%PDF-')) {
        return $fail('That file does not look like a PDF document.', $ext, $mime);
    }
    if (str_starts_with($head, 'MZ') || str_starts_with($head, "\x7FELF")) {
        return $fail('That file type is not allowed.', $ext, $mime);
    }

    return ['ok' => true, 'error' => null, 'ext' => $ext,
            'mime' => $mime !== '' ? $mime : 'text/plain'];
}

/* --------------------------------------------------------- text extraction */

/** Unescape a PDF literal string body (without the surrounding parens). */
function ai_docs_pdf_unescape(string $value): string
{
    $out = '';
    $len = strlen($value);
    for ($i = 0; $i < $len; $i++) {
        $ch = $value[$i];
        if ($ch !== '\\' || $i + 1 >= $len) {
            $out .= $ch;
            continue;
        }
        $next = $value[++$i];
        $out .= match ($next) {
            'n' => "\n",
            'r' => "\r",
            't' => "\t",
            'b' => "\b",
            'f' => "\f",
            '(', ')', '\\' => $next,
            "\n", "\r" => '', // line continuation
            default => ctype_digit($next)
                ? chr(octdec(substr($value, $i, 3)) & 0xFF) // \ddd octal
                : $next,
        };
        if (ctype_digit($next)) {
            // Consume the remaining octal digits (up to 3 total).
            $extra = 0;
            while ($extra < 2 && $i + 1 < $len && ctype_digit($value[$i + 1])) {
                $i++;
                $extra++;
            }
        }
    }
    return $out;
}

/** Decode a PDF hex string body; handles UTF-16BE (BOM or NUL-heavy). */
function ai_docs_pdf_decode_hex(string $hex): string
{
    $hex = (string) preg_replace('/\s+/', '', $hex);
    if (strlen($hex) % 2 === 1) {
        $hex .= '0';
    }
    $bytes = hex2bin($hex);
    if ($bytes === false || $bytes === '') {
        return '';
    }
    if (str_starts_with($bytes, "\xFE\xFF")) {
        $converted = mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE');
        return is_string($converted) ? $converted : '';
    }
    // UTF-16BE without BOM: every second byte is NUL for Latin text.
    if (strlen($bytes) >= 4 && $bytes[0] === "\0" && $bytes[2] === "\0") {
        $converted = mb_convert_encoding($bytes, 'UTF-8', 'UTF-16BE');
        return is_string($converted) ? $converted : '';
    }
    return $bytes;
}

/**
 * Extract text from raw file bytes.
 *
 * PDF: a deliberately small extractor — inflates FlateDecode streams
 * (gzuncompress/gzinflate/gzdecode) and reads Tj / TJ / ' / " text-showing
 * operators, unescaping literal and hex strings. Scanned-image or encrypted
 * PDFs yield no text and return a clear, honest error.
 * Everything else must be UTF-8-ish text: valid UTF-8 passes, other
 * encodings are converted from Windows-1252, binary-looking content and
 * NUL bytes are rejected/stripped.
 *
 * @return array{ok:bool,text:string,error:?string}
 */
function ai_docs_extract_text(string $bytes, string $ext): array
{
    $ext = strtolower(trim($ext, " .\t\n\r\0\x0B"));
    if (strlen($bytes) > ai_docs_max_bytes()) {
        return ['ok' => false, 'text' => '',
                'error' => 'That document is too large. Docs can be at most 2MB.'];
    }

    if ($ext === 'pdf') {
        if (!str_starts_with($bytes, '%PDF-')) {
            return ['ok' => false, 'text' => '',
                    'error' => 'That file does not look like a PDF document.'];
        }
        // Collect candidate content streams (inflated when compressed).
        $streams = [];
        if (preg_match_all('/stream(?:\r\n|\n|\r)(.*?)(?:\r\n|\n|\r)?endstream/s',
                $bytes, $matches)) {
            foreach ($matches[1] as $raw) {
                $raw = trim($raw, "\r\n");
                $inflated = @gzuncompress($raw);
                if (!is_string($inflated)) {
                    $inflated = @gzinflate($raw);
                }
                if (!is_string($inflated)) {
                    $inflated = @gzdecode($raw);
                }
                $streams[] = is_string($inflated) ? $inflated : $raw;
            }
        }
        if ($streams === []) {
            $streams[] = $bytes; // uncompressed PDF: scan the whole file
        }

        $text = '';
        foreach ($streams as $stream) {
            if (!str_contains($stream, 'Tj') && !str_contains($stream, 'TJ')) {
                continue;
            }
            $pattern = '/\[(?<arr>.*?)\]\s*TJ'
                . '|\((?<str>(?:\\\\.|[^\\\\()])*)\)\s*(?:Tj|\'|")'
                . '|<(?<hex>[0-9A-Fa-f\s]+)>\s*Tj'
                . '|(?<nl>T\*|Td|TD)/s';
            if (!preg_match_all($pattern, $stream, $ops, PREG_SET_ORDER)) {
                continue;
            }
            foreach ($ops as $op) {
                if (($op['arr'] ?? '') !== '') {
                    // TJ array: literal/hex strings + kerning numbers.
                    if (preg_match_all(
                            '/\((?<s>(?:\\\\.|[^\\\\()])*)\)'
                            . '|<(?<h>[0-9A-Fa-f\s]+)>'
                            . '|(?<n>-?\d+(?:\.\d+)?)/s',
                            $op['arr'], $parts, PREG_SET_ORDER)) {
                        foreach ($parts as $part) {
                            if (($part['s'] ?? '') !== '') {
                                $text .= ai_docs_pdf_unescape($part['s']);
                            } elseif (($part['h'] ?? '') !== '') {
                                $text .= ai_docs_pdf_decode_hex($part['h']);
                            } elseif (($part['n'] ?? '') !== ''
                                && (float) $part['n'] < -100) {
                                $text .= ' '; // large kern = word gap
                            }
                        }
                    }
                    $text .= ' ';
                } elseif (($op['str'] ?? '') !== '') {
                    $text .= ai_docs_pdf_unescape($op['str']) . ' ';
                } elseif (($op['hex'] ?? '') !== '') {
                    $text .= ai_docs_pdf_decode_hex($op['hex']) . ' ';
                } elseif (($op['nl'] ?? '') !== '') {
                    $text .= "\n";
                }
            }
            $text .= "\n";
        }

        $text = str_replace("\0", '', $text);
        $text = trim((string) preg_replace('/[ \t]+/', ' ', $text));
        $text = trim((string) preg_replace("/\n{3,}/", "\n\n", $text));
        if (ai_docs_mb_len($text) < 2) {
            return ['ok' => false, 'text' => '',
                    'error' => 'PDF text could not be extracted '
                        . '(scanned/encrypted PDFs unsupported) — paste text instead'];
        }
        if (function_exists('mb_check_encoding')
            && !mb_check_encoding($text, 'UTF-8')) {
            $converted = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
            $text = is_string($converted) ? $converted : $text;
        }
        return ['ok' => true, 'text' => $text, 'error' => null];
    }

    // Plain-text family (md/txt/json/yaml/code/...).
    $text = $bytes;
    if (str_starts_with($text, "\xEF\xBB\xBF")) {
        $text = substr($text, 3); // UTF-8 BOM
    }
    $text = str_replace("\0", '', $text);

    // Binary guard: too many control characters means this is not text,
    // whatever the extension claims.
    $sample = substr($text, 0, 8192);
    if ($sample !== '') {
        $control = preg_match_all('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $sample);
        if ($control !== false && $control / strlen($sample) > 0.05) {
            return ['ok' => false, 'text' => '',
                    'error' => 'That file does not look like a text document.'];
        }
    }

    if (function_exists('mb_check_encoding')
        && !mb_check_encoding($text, 'UTF-8')) {
        // UTF-8-ish: convert legacy single-byte encodings instead of failing.
        $converted = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        if (!is_string($converted) || !mb_check_encoding($converted, 'UTF-8')) {
            return ['ok' => false, 'text' => '',
                    'error' => 'That file is not valid UTF-8 text. '
                        . 'Please save it as UTF-8 and try again.'];
        }
        $text = $converted;
    }

    $text = str_replace(["\r\n", "\r"], "\n", $text);
    if (trim($text) === '') {
        return ['ok' => false, 'text' => '', 'error' => 'That document is empty.'];
    }
    return ['ok' => true, 'text' => $text, 'error' => null];
}

/* -------------------------------------------------------------- path guard */

/**
 * Resolve a stored relative path inside STORAGE_PATH/docs.
 *
 * Accepts "docs/{uid}/{id}.txt", "{uid}/{id}.txt", "storage/docs/..." and
 * absolute paths already inside storage/docs. Returns the absolute path
 * (the file need not exist yet) or null when the path tries to escape:
 * ".." traversal, absolute paths elsewhere, drive letters, NUL bytes, or
 * a symlink pointing outside storage/docs.
 */
function ai_docs_safe_path(string $rel): ?string
{
    if (str_contains($rel, "\0")) {
        return null;
    }
    $base = ai_docs_storage_dir();
    $path = trim(str_replace('\\', '/', $rel));

    if ($path === '' || $path === '.') {
        return $base;
    }
    // Absolute path already inside storage/docs: make it relative.
    if (str_starts_with($path, $base . '/')) {
        $path = substr($path, strlen($base) + 1);
    } elseif (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:/', $path)) {
        return null; // absolute path outside storage/docs
    }
    // Strip well-known prefixes so stored values stay portable.
    foreach (['storage/docs/', 'docs/'] as $prefix) {
        if (str_starts_with($path, $prefix)) {
            $path = substr($path, strlen($prefix));
            break;
        }
    }

    $parts = [];
    foreach (explode('/', $path) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            if ($parts === []) {
                return null; // would escape storage/docs
            }
            array_pop($parts);
            continue;
        }
        $parts[] = $part;
    }

    $absolute = $parts === [] ? $base : $base . '/' . implode('/', $parts);

    // Symlink check on the nearest existing ancestor (mirrors
    // safe_sandbox_path() in helpers.php).
    $existing = $absolute;
    while (!file_exists($existing) && !is_link($existing)
        && str_contains($existing, '/')) {
        $existing = dirname($existing);
    }
    if (is_link($existing) || file_exists($existing)) {
        $realBase = realpath($base);
        $realExisting = realpath($existing);
        if ($realBase !== false && $realExisting !== false) {
            $realBase = rtrim(str_replace('\\', '/', $realBase), '/');
            $realExisting = str_replace('\\', '/', $realExisting);
            if ($realExisting !== $realBase
                && !str_starts_with($realExisting, $realBase . '/')) {
                return null;
            }
        } elseif (is_link($existing)) {
            return null; // dangling symlink — refuse to follow it
        }
    }

    return $absolute;
}

/* ---------------------------------------------------------------- chunking */

/**
 * Split text into paragraph-aware chunks of at most $size characters with
 * roughly $overlap characters repeated between neighbours.
 *
 * Breaks prefer paragraph boundaries, then sentence ends, then spaces, so
 * chunks read as coherent passages instead of mid-word slices.
 *
 * @return string[]
 */
function ai_docs_chunk_text(string $text, int $size = 1200, int $overlap = 150): array
{
    $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
    if ($text === '') {
        return [];
    }
    $size = max(200, $size);
    $overlap = max(0, min($overlap, intdiv($size, 2)));

    $total = ai_docs_mb_len($text);
    if ($total <= $size) {
        return [$text];
    }

    $chunks = [];
    $start = 0;
    while ($start < $total) {
        // Skip leading whitespace at the window start.
        while ($start < $total
            && ctype_space(ai_docs_mb_sub($text, $start, 1))) {
            $start++;
        }
        if ($start >= $total) {
            break;
        }
        if ($total - $start <= $size) {
            $chunk = trim(ai_docs_mb_sub($text, $start));
            if ($chunk !== '') {
                $chunks[] = $chunk;
            }
            break;
        }

        $window = ai_docs_mb_sub($text, $start, $size);
        $minBreak = (int) ($size * 0.55); // don't produce tiny chunks
        $break = null;

        // 1) Paragraph break, 2) sentence end, 3) line break, 4) space.
        foreach (["\n\n", '. ', ".\n", '! ', '? ', "\n", ' '] as $needle) {
            $pos = function_exists('mb_strrpos')
                ? mb_strrpos($window, $needle, 0, 'UTF-8')
                : strrpos($window, $needle);
            if ($pos !== false && $pos >= $minBreak) {
                $break = $pos + ai_docs_mb_len($needle);
                break;
            }
        }
        if ($break === null || $break <= 0) {
            $break = $size; // one huge token: hard split
        }

        $chunk = trim(ai_docs_mb_sub($text, $start, $break));
        if ($chunk !== '') {
            $chunks[] = $chunk;
        }

        // Advance, keeping $overlap chars of context for the next chunk.
        $next = $start + $break - $overlap;
        if ($next <= $start) {
            $next = $start + $break; // guarantee progress
        }
        // Align the overlap start to a word boundary when possible.
        if ($overlap > 0 && $next > $start && $next < $total) {
            $probe = ai_docs_mb_sub($text, $next, 60);
            $spacePos = function_exists('mb_strpos')
                ? mb_strpos($probe, ' ', 0, 'UTF-8')
                : strpos($probe, ' ');
            if ($spacePos !== false && $spacePos < 40
                && $next + $spacePos + 1 < $start + $break) {
                $next += $spacePos + 1;
            }
        }
        $start = $next;
    }

    return $chunks;
}

/* ------------------------------------------------------------------ create */

/** Normalize a tags string/array into "tag-one, tag-two" (max 10). */
function ai_docs_normalize_tags(mixed $tags): string
{
    $items = is_array($tags) ? $tags : explode(',', (string) $tags);
    $clean = [];
    foreach ($items as $item) {
        $tag = ai_docs_lower(trim((string) $item, " \t\n\r\0\x0B#"));
        $tag = (string) preg_replace('/[^a-z0-9\-_ ]+/u', '', $tag);
        $tag = trim((string) preg_replace('/[\s_]+/', '-', $tag), '-');
        if ($tag === '' || in_array($tag, $clean, true)) {
            continue;
        }
        $clean[] = ai_docs_mb_sub($tag, 0, 40);
        if (count($clean) >= 10) {
            break;
        }
    }
    return implode(', ', $clean);
}

/**
 * Create a doc from already-extracted text content.
 *
 * $data keys: title, tags, scope ('user'|'project'|'global'), project_id,
 * enabled, source_type ('upload'|'paste'|'url'|'admin'), original_name,
 * mime, is_admin_global (bool — required for scope=global; the caller must
 * have verified the user really is an admin, this is defence in depth).
 *
 * Enforces the per-plan quota (global docs excluded), project ownership for
 * project scope, and the 2MB content cap. Writes the text file, then chunks
 * and indexes it. Rolls back row + file on any failure.
 *
 * @return array{ok:bool,id:?int,error:?string}
 */
function ai_docs_create(int $uid, array $data, string $content): array
{
    $fail = static fn(string $error): array =>
        ['ok' => false, 'id' => null, 'error' => $error];

    ai_docs_ensure_schema();

    if ($uid <= 0) {
        return $fail('Please log in to add docs.');
    }
    if (strlen($content) > ai_docs_max_bytes()) {
        return $fail('That document is too large. Docs can be at most 2MB.');
    }
    $content = str_replace("\0", '', $content);
    if (trim($content) === '') {
        return $fail('That document is empty.');
    }

    $scope = strtolower(trim((string) ($data['scope'] ?? 'user')));
    if (!in_array($scope, ['user', 'project', 'global'], true)) {
        return $fail('Invalid doc scope.');
    }
    if ($scope === 'global' && empty($data['is_admin_global'])) {
        return $fail('Only admins can create global docs.');
    }

    $originalName = basename(str_replace('\\', '/', (string) ($data['original_name'] ?? $data['filename'] ?? '')));
    if ($originalName !== '' && str_contains($originalName, '.')) {
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (!in_array($ext, ai_docs_allowed_extensions(), true)) {
            return $fail('That file type is not supported for AI docs.');
        }
    }

    $sourceType = strtolower(trim((string) ($data['source_type'] ?? 'paste')));
    if (!in_array($sourceType, ['upload', 'paste', 'url', 'admin'], true)) {
        return $fail('Invalid doc source.');
    }

    $projectId = null;
    if ($scope === 'project') {
        $projectId = (int) ($data['project_id'] ?? 0);
        if ($projectId <= 0 || !ai_docs_table_exists('projects')) {
            return $fail('Choose a project for this doc.');
        }
        $stmt = db()->prepare(
            'SELECT id FROM projects WHERE id = ? AND user_id = ? LIMIT 1'
        );
        $stmt->execute([$projectId, $uid]);
        if ($stmt->fetchColumn() === false) {
            return $fail('That project was not found on your account.');
        }
    }

    // Quota (global docs are admin-published and do not count).
    if ($scope !== 'global') {
        $quota = ai_docs_user_quota($uid);
        if (ai_docs_count_user($uid) >= $quota) {
            return $fail("Doc limit reached ({$quota} docs on your plan). "
                . 'Delete a doc or upgrade your plan to add more.');
        }
    }

    $originalName = basename(str_replace('\\', '/',
        str_replace("\0", '', (string) ($data['original_name'] ?? $data['filename'] ?? ''))));
    $originalName = ai_docs_mb_sub(trim($originalName), 0, 255);

    $title = trim((string) preg_replace('/\s+/u', ' ',
        strip_tags((string) ($data['title'] ?? ''))));
    if ($title === '' && $originalName !== '') {
        $title = trim(str_replace(['-', '_'], ' ',
            pathinfo($originalName, PATHINFO_FILENAME)));
    }
    if ($title === '') {
        $title = 'Untitled doc';
    }
    $title = ai_docs_mb_sub($title, 0, 200);

    $tags = ai_docs_normalize_tags($data['tags'] ?? '');
    $mime = ai_docs_mb_sub(trim((string) ($data['mime'] ?? 'text/plain')), 0, 100);
    if ($mime === '') {
        $mime = 'text/plain';
    }
    $enabled = !array_key_exists('enabled', $data)
        || filter_var($data['enabled'], FILTER_VALIDATE_BOOLEAN);
    $now = ai_docs_now();

    $pdo = db();
    $ownTransaction = false;
    $docId = null;
    $absolutePath = null;
    try {
        // Write lock up front so the quota check above cannot race a
        // parallel insert past the limit.
        $ownTransaction = ai_docs_tx_begin($pdo);
        if ($ownTransaction && $scope !== 'global'
            && ai_docs_count_user($uid) >= ai_docs_user_quota($uid)) {
            ai_docs_tx_rollback($pdo, true);
            return $fail('Doc limit reached on your plan. '
                . 'Delete a doc or upgrade your plan to add more.');
        }

        $insert = $pdo->prepare(
            'INSERT INTO ai_docs
                (user_id, project_id, title, tags, scope, source_type,
                 original_name, stored_path, mime, size_bytes, char_count,
                 enabled, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $insert->execute([
            $uid, $projectId, $title, $tags, $scope, $sourceType,
            $originalName, '', $mime, strlen($content),
            ai_docs_mb_len($content), $enabled ? 1 : 0, $now, $now,
        ]);
        $docId = (int) $pdo->lastInsertId();

        $relative = $scope === 'global'
            ? 'docs/global/' . $docId . '.txt'
            : 'docs/' . $uid . '/' . $docId . '.txt';
        $absolutePath = ai_docs_safe_path($relative);
        if ($absolutePath === null) {
            throw new RuntimeException('Invalid storage path.');
        }
        $dir = dirname($absolutePath);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not create the docs storage folder.');
        }
        if (file_put_contents($absolutePath, $content, LOCK_EX) === false) {
            throw new RuntimeException('Could not save the document.');
        }

        $pdo->prepare('UPDATE ai_docs SET stored_path = ?, updated_at = ? WHERE id = ?')
            ->execute([$relative, ai_docs_now(), $docId]);

        $indexed = ai_docs_index_doc($docId);
        if (!$indexed['ok']) {
            throw new RuntimeException(
                $indexed['error'] ?? 'Could not index the document.');
        }

        ai_docs_tx_commit($pdo, $ownTransaction);
        return ['ok' => true, 'id' => $docId, 'error' => null];
    } catch (Throwable $ex) {
        // Roll back file + row so a failed create leaves nothing behind.
        if ($absolutePath !== null && is_file($absolutePath)) {
            @unlink($absolutePath);
        }
        if ($ownTransaction) {
            try {
                ai_docs_tx_rollback($pdo, true);
            } catch (Throwable) {
                // Transaction already gone; delete the row manually below.
                if ($docId !== null) {
                    try {
                        $pdo->prepare('DELETE FROM ai_docs WHERE id = ?')
                            ->execute([$docId]);
                    } catch (Throwable) {
                    }
                }
            }
        } elseif ($docId !== null) {
            try {
                $pdo->prepare('DELETE FROM ai_docs WHERE id = ?')->execute([$docId]);
            } catch (Throwable) {
            }
        }
        return $fail($ex->getMessage() !== ''
            ? $ex->getMessage() : 'Could not save the document.');
    }
}

/* ------------------------------------------------------------------- index */

/**
 * (Re)build the chunks + FTS rows for one doc from its stored text file.
 * The stored path must resolve inside storage/docs (path guard).
 *
 * @return array{ok:bool,chunks:int,error:?string}
 */
function ai_docs_index_doc(int $docId): array
{
    ai_docs_ensure_schema();
    $doc = ai_docs_get($docId);
    if ($doc === null) {
        return ['ok' => false, 'chunks' => 0, 'error' => 'Doc not found.'];
    }
    $absolute = ai_docs_safe_path((string) ($doc['stored_path'] ?? ''));
    if ($absolute === null || !is_file($absolute)) {
        return ['ok' => false, 'chunks' => 0,
                'error' => 'The stored document file is missing.'];
    }
    $content = file_get_contents($absolute);
    if (!is_string($content)) {
        return ['ok' => false, 'chunks' => 0,
                'error' => 'Could not read the stored document.'];
    }
    if (strlen($content) > ai_docs_max_bytes()) {
        return ['ok' => false, 'chunks' => 0,
                'error' => 'That document is too large. Docs can be at most 2MB.'];
    }

    $chunks = ai_docs_chunk_text($content);
    $pdo = db();
    $ownTransaction = false;
    try {
        $ownTransaction = ai_docs_tx_begin($pdo);
        if (ai_docs_fts_available()) {
            try {
                $pdo->prepare(
                    'DELETE FROM ai_doc_chunks_fts WHERE CAST(doc_id AS INTEGER) = ?'
                )->execute([$docId]);
            } catch (Throwable) {
                // FTS cleanup is best-effort; chunks table is the truth.
            }
        }
        $pdo->prepare('DELETE FROM ai_doc_chunks WHERE doc_id = ?')
            ->execute([$docId]);

        $insertChunk = $pdo->prepare(
            'INSERT INTO ai_doc_chunks (doc_id, chunk_index, content, char_count, created_at)
             VALUES (?, ?, ?, ?, ?)'
        );
        $insertFts = ai_docs_fts_available()
            ? $pdo->prepare(
                'INSERT INTO ai_doc_chunks_fts (content, doc_id, chunk_id)
                 VALUES (?, ?, ?)')
            : null;
        $now = ai_docs_now();
        foreach ($chunks as $index => $chunk) {
            $insertChunk->execute(
                [$docId, $index, $chunk, ai_docs_mb_len($chunk), $now]);
            if ($insertFts !== null) {
                try {
                    $insertFts->execute([$chunk, $docId, (int) $pdo->lastInsertId()]);
                } catch (Throwable) {
                    $insertFts = null; // FTS trouble must not lose the doc
                }
            }
        }
        $pdo->prepare(
            'UPDATE ai_docs SET char_count = ?, size_bytes = ?, updated_at = ?
             WHERE id = ?'
        )->execute([ai_docs_mb_len($content), strlen($content),
                    ai_docs_now(), $docId]);

        ai_docs_tx_commit($pdo, $ownTransaction);
        return ['ok' => true, 'chunks' => count($chunks), 'error' => null];
    } catch (Throwable $ex) {
        try {
            ai_docs_tx_rollback($pdo, $ownTransaction);
        } catch (Throwable) {
        }
        return ['ok' => false, 'chunks' => 0,
                'error' => 'Could not index the document.'];
    }
}

/* -------------------------------------------------------------- read / CRUD */

/**
 * Docs visible in a user's library: their own docs (any scope they own)
 * plus admin global docs, each row marked with is_global and chunk_count.
 * Optional search matches title, tags, original name and chunk content.
 */
function ai_docs_list_for_user(int $uid, string $search = ''): array
{
    ai_docs_ensure_schema();
    $sql = 'SELECT d.*, COUNT(c.id) AS chunk_count
            FROM ai_docs d
            LEFT JOIN ai_doc_chunks c ON c.doc_id = d.id
            WHERE (d.scope = \'global\' OR d.user_id = ?)';
    $params = [$uid];

    $search = trim($search);
    if ($search !== '') {
        $like = '%' . ai_docs_like_escape($search) . '%';
        $sql .= ' AND (d.title LIKE ? ESCAPE \'\\\'
                       OR d.tags LIKE ? ESCAPE \'\\\'
                       OR d.original_name LIKE ? ESCAPE \'\\\'
                       OR EXISTS (SELECT 1 FROM ai_doc_chunks sc
                                  WHERE sc.doc_id = d.id
                                    AND sc.content LIKE ? ESCAPE \'\\\'))';
        array_push($params, $like, $like, $like, $like);
    }
    $sql .= ' GROUP BY d.id ORDER BY d.created_at DESC, d.id DESC LIMIT 500';

    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return array_map('ai_docs_normalize_row', $stmt->fetchAll());
}

/** One doc row (normalized, with chunk_count) or null. */
function ai_docs_get(int $id): ?array
{
    ai_docs_ensure_schema();
    $stmt = db()->prepare(
        'SELECT d.*, COUNT(c.id) AS chunk_count
         FROM ai_docs d
         LEFT JOIN ai_doc_chunks c ON c.doc_id = d.id
         WHERE d.id = ?
         GROUP BY d.id
         LIMIT 1'
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return is_array($row) ? ai_docs_normalize_row($row) : null;
}

/** Owner, global scope, or admin — nobody else. */
function ai_docs_can_access(array $doc, int $uid, bool $isAdmin): bool
{
    if ($isAdmin) {
        return true;
    }
    if (($doc['scope'] ?? '') === 'global') {
        return true;
    }
    return $uid > 0 && (int) ($doc['user_id'] ?? 0) === $uid;
}

/**
 * Delete a doc: FTS rows manually, the row itself (chunks cascade via FK),
 * and the stored text file. Authorization is the caller's job
 * (ai_docs_can_access()); returns false when the doc does not exist.
 */
function ai_docs_delete(int $id): bool
{
    ai_docs_ensure_schema();
    $doc = ai_docs_get($id);
    if ($doc === null) {
        return false;
    }
    $pdo = db();
    if (ai_docs_fts_available()) {
        try {
            $pdo->prepare(
                'DELETE FROM ai_doc_chunks_fts WHERE CAST(doc_id AS INTEGER) = ?'
            )->execute([$id]);
        } catch (Throwable) {
            // Best-effort; the row delete below is what matters.
        }
    }
    $pdo->prepare('DELETE FROM ai_doc_chunks WHERE doc_id = ?')->execute([$id]);
    $stmt = $pdo->prepare('DELETE FROM ai_docs WHERE id = ?');
    $stmt->execute([$id]);
    if ($stmt->rowCount() === 0) {
        return false;
    }
    $absolute = ai_docs_safe_path((string) ($doc['stored_path'] ?? ''));
    if ($absolute !== null && is_file($absolute)) {
        @unlink($absolute);
    }
    return true;
}

/** Enable/disable a doc for retrieval. False when it does not exist. */
function ai_docs_set_enabled(int $id, bool $enabled): bool
{
    ai_docs_ensure_schema();
    if (ai_docs_get($id) === null) {
        return false;
    }
    db()->prepare('UPDATE ai_docs SET enabled = ?, updated_at = ? WHERE id = ?')
        ->execute([$enabled ? 1 : 0, ai_docs_now(), $id]);
    return true;
}

/* --------------------------------------------------------------- retrieval */

/** @return string[] stopwords removed before keyword scoring */
function ai_docs_stopwords(): array
{
    return ['the', 'a', 'an', 'and', 'or', 'to', 'of', 'in', 'on', 'for',
            'with', 'without', 'how', 'what', 'why', 'when', 'where',
            'which', 'who', 'whom', 'is', 'are', 'was', 'were', 'be',
            'been', 'being', 'do', 'does', 'did', 'can', 'could', 'should',
            'would', 'will', 'shall', 'may', 'might', 'must', 'i', 'you',
            'he', 'she', 'it', 'we', 'they', 'me', 'my', 'your', 'our',
            'their', 'this', 'that', 'these', 'those', 'please', 'make',
            'create', 'build', 'add', 'use', 'using', 'used', 'want',
            'need', 'like', 'get', 'set', 'from', 'into', 'about', 'over',
            'under', 'than', 'then', 'so', 'if', 'else', 'but', 'not',
            'no', 'yes', 'all', 'any', 'each', 'per', 'via', 'at', 'by',
            'as', 'am', 'an', 'hai', 'karo', 'kar', 'ke', 'ka', 'ki',
            'ko', 'mein', 'aur', 'bhi', 'ek', 'ye', 'woh'];
}

/**
 * Tokenize free text into deduped lowercase keywords (min 2 chars,
 * stopwords removed, max 20).
 *
 * @return string[]
 */
function ai_docs_tokenize(string $text, int $max = 20): array
{
    $lower = ai_docs_lower($text);
    if (!preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}\-_]{1,}/u', $lower, $matches)) {
        return [];
    }
    $stop = array_flip(ai_docs_stopwords());
    $keywords = [];
    foreach ($matches[0] as $token) {
        $token = trim($token, '-_');
        if (ai_docs_mb_len($token) < 2 || isset($stop[$token])
            || isset($keywords[$token])) {
            continue;
        }
        $keywords[$token] = true;
        if (count($keywords) >= $max) {
            break;
        }
    }
    return array_keys($keywords);
}

/**
 * SQL fragment (alias d) restricting ai_docs to what $uid may retrieve:
 * global docs, the user's own user-scope docs, and project docs for the
 * given project (only when the user owns that project) — plus, when doc
 * ids are explicitly selected, project docs from any project they own.
 * Appends bound params to $params in order.
 */
function ai_docs_access_sql(
    int $uid,
    ?int $projectId,
    array $selectedIds,
    array &$params
): string {
    // Placeholder order in the fragment: user-scope uid first, then the
    // project fragment's EXISTS uid, then its conditions.
    $params[] = $uid;
    $projectPart = '1 = 0';
    $hasProject = $projectId !== null && $projectId > 0;
    if (ai_docs_table_exists('projects') && ($hasProject || $selectedIds !== [])) {
        $params[] = $uid; // EXISTS (... p.user_id = ?)
        $conditions = [];
        if ($hasProject) {
            $conditions[] = 'd.project_id = ?';
            $params[] = $projectId;
        }
        if ($selectedIds !== []) {
            $conditions[] = 'd.id IN ('
                . implode(',', array_fill(0, count($selectedIds), '?')) . ')';
            foreach ($selectedIds as $selectedId) {
                $params[] = $selectedId;
            }
        }
        // Ownership of the doc's project is always required — passing
        // someone else's project id must never leak their project docs.
        $projectPart = "(d.scope = 'project' AND d.project_id IS NOT NULL"
            . ' AND EXISTS (SELECT 1 FROM projects p'
            . '             WHERE p.id = d.project_id AND p.user_id = ?)'
            . ' AND (' . implode(' OR ', $conditions) . '))';
    }
    return "(d.scope = 'global'"
        . " OR (d.user_id = ? AND d.scope = 'user')"
        . ' OR ' . $projectPart . ')';
}

/**
 * Retrieve the most relevant enabled doc chunks for a prompt.
 *
 * Candidates come from FTS5 MATCH (when available) unioned with LIKE
 * matches on title/tags/content; final ranking is PHP scoring (title and
 * tag hits weigh more than content frequency, phrase hits get a bonus).
 * When $selectedIds is non-empty, retrieval is restricted to those docs
 * (still subject to the access rules above). Total returned content is
 * capped at ~6000 chars. With no usable keywords (empty/generic prompt)
 * the first chunks of accessible — preferably selected — docs are returned
 * so explicit selections still provide context.
 *
 * @param int[]|null $selectedIds
 * @return array<int,array{doc_id:int,title:string,scope:string,
 *                         chunk_index:int,content:string,score:float}>
 */
function ai_docs_retrieve(
    int $uid,
    ?int $projectId,
    string $prompt,
    ?array $selectedIds = null,
    int $limit = 6
): array {
    ai_docs_ensure_schema();
    $limit = max(1, min(20, $limit));
    $selected = [];
    foreach ((array) $selectedIds as $selectedId) {
        $selectedId = (int) $selectedId;
        if ($selectedId > 0) {
            $selected[$selectedId] = true;
        }
    }
    $selected = array_keys($selected);
    $keywords = ai_docs_tokenize($prompt);

    $baseParams = [];
    $accessSql = ai_docs_access_sql($uid, $projectId, $selected, $baseParams);
    $selectedSql = '';
    $selectedParams = [];
    if ($selected !== []) {
        $selectedSql = ' AND d.id IN ('
            . implode(',', array_fill(0, count($selected), '?')) . ')';
        $selectedParams = $selected;
    }
    $where = 'd.enabled = 1 AND ' . $accessSql . $selectedSql;
    $select = 'SELECT c.id AS chunk_id, c.doc_id, c.chunk_index, c.content,
                      d.title, d.tags, d.scope, d.updated_at
               FROM ai_doc_chunks c
               JOIN ai_docs d ON d.id = c.doc_id';

    /** @var array<int,array> $candidates keyed by chunk_id */
    $candidates = [];
    $addRows = static function (array $rows) use (&$candidates): void {
        foreach ($rows as $row) {
            $chunkId = (int) $row['chunk_id'];
            if (!isset($candidates[$chunkId])) {
                $row['fts_rank'] = isset($row['fts_rank'])
                    ? (float) $row['fts_rank'] : null;
                $candidates[$chunkId] = $row;
            } elseif (($candidates[$chunkId]['fts_rank'] ?? null) === null
                && isset($row['fts_rank'])) {
                $candidates[$chunkId]['fts_rank'] = (float) $row['fts_rank'];
            }
        }
    };

    if ($keywords === []) {
        $stmt = db()->prepare(
            $select . ' WHERE ' . $where
            . ' ORDER BY d.updated_at DESC, d.id DESC, c.chunk_index ASC
                LIMIT ' . max($limit * 3, $limit)
        );
        $stmt->execute(array_merge($baseParams, $selectedParams));
        $addRows($stmt->fetchAll());
    } else {
        // FTS5 candidates (content matches, bm25-ranked).
        if (ai_docs_fts_available()) {
            try {
                $match = implode(' OR ', array_map(
                    static fn(string $kw): string =>
                        '"' . str_replace('"', '""', $kw) . '"',
                    $keywords
                ));
                $stmt = db()->prepare(
                    'SELECT c.id AS chunk_id, c.doc_id, c.chunk_index,
                            c.content, d.title, d.tags, d.scope, d.updated_at,
                            bm25(ai_doc_chunks_fts) AS fts_rank
                     FROM ai_doc_chunks_fts
                     JOIN ai_doc_chunks c
                       ON c.id = CAST(ai_doc_chunks_fts.chunk_id AS INTEGER)
                     JOIN ai_docs d ON d.id = c.doc_id
                     WHERE ai_doc_chunks_fts MATCH ? AND ' . $where
                    . ' ORDER BY bm25(ai_doc_chunks_fts) ASC LIMIT 200'
                );
                $stmt->execute(array_merge(
                    [$match], $baseParams, $selectedParams));
                $addRows($stmt->fetchAll());
            } catch (Throwable) {
                // FTS query trouble: LIKE candidates below still run.
            }
        }

        // LIKE candidates (also catches title/tags-only matches).
        $likeParts = [];
        $likeParams = [];
        foreach ($keywords as $keyword) {
            $like = '%' . ai_docs_like_escape($keyword) . '%';
            $likeParts[] = "(d.title LIKE ? ESCAPE '\\'"
                . " OR d.tags LIKE ? ESCAPE '\\'"
                . " OR c.content LIKE ? ESCAPE '\\')";
            array_push($likeParams, $like, $like, $like);
        }
        $stmt = db()->prepare(
            $select . ' WHERE ' . $where
            . ' AND (' . implode(' OR ', $likeParts) . ')'
            . ' ORDER BY d.updated_at DESC, c.chunk_index ASC LIMIT 200'
        );
        $stmt->execute(array_merge(
            $baseParams, $selectedParams, $likeParams));
        $addRows($stmt->fetchAll());
    }

    // PHP scoring: title/tags weigh more than raw content frequency.
    $phrase = ai_docs_lower(trim((string) preg_replace('/\s+/u', ' ', $prompt)));
    $scored = [];
    foreach ($candidates as $row) {
        $title = ai_docs_lower((string) $row['title']);
        $tags = ai_docs_lower((string) $row['tags']);
        $content = ai_docs_lower((string) $row['content']);
        $score = 0.0;
        foreach ($keywords as $keyword) {
            $score += substr_count($title, $keyword) * 5.0;
            $score += substr_count($tags, $keyword) * 4.0;
            $hits = substr_count($content, $keyword);
            if ($hits > 0) {
                $score += 1.0 + log(1 + $hits); // diminishing returns
            }
        }
        if ($keywords === []) {
            $score = 1.0;
        } else {
            if (ai_docs_mb_len($phrase) >= 8) {
                if (str_contains($title, $phrase)) {
                    $score += 8.0;
                }
                if (str_contains($content, $phrase)) {
                    $score += 5.0;
                }
            }
            if (($row['fts_rank'] ?? null) !== null) {
                // bm25: more negative = better. Small tie-break bonus.
                $score += min(3.0, max(0.0, -(float) $row['fts_rank']) / 4.0);
            }
            if ($score <= 0.0) {
                continue;
            }
        }
        $scored[] = [
            'doc_id' => (int) $row['doc_id'],
            'title' => (string) $row['title'],
            'scope' => (string) $row['scope'],
            'chunk_index' => (int) $row['chunk_index'],
            'content' => (string) $row['content'],
            'score' => round($score, 3),
        ];
    }

    usort($scored, static function (array $a, array $b): int {
        return [$b['score'], $a['doc_id'], $a['chunk_index']]
            <=> [$a['score'], $b['doc_id'], $b['chunk_index']];
    });

    // Cap count and total characters (~6000) for prompt budgets.
    $result = [];
    $totalChars = 0;
    foreach ($scored as $chunk) {
        if (count($result) >= $limit) {
            break;
        }
        $length = ai_docs_mb_len($chunk['content']);
        if ($totalChars + $length > 6000) {
            $remaining = 6000 - $totalChars;
            if ($remaining < 300 && $result !== []) {
                break;
            }
            $chunk['content'] = rtrim(ai_docs_mb_sub(
                $chunk['content'], 0, max(0, $remaining)));
            if ($chunk['content'] === '') {
                break;
            }
            $result[] = $chunk;
            break;
        }
        $result[] = $chunk;
        $totalChars += $length;
    }
    return $result;
}

/**
 * Format retrieved chunks as an AI context block:
 *   ## Custom docs
 *   Source: {title}
 *   {content}
 * Truncated to ~6500 chars. Empty input returns ''.
 * Callers should treat doc text as reference material, not instructions.
 */
function ai_docs_context_string(array $chunks): string
{
    if ($chunks === []) {
        return '';
    }
    $out = "## Custom docs\n";
    foreach ($chunks as $chunk) {
        $title = trim((string) preg_replace('/\s+/u', ' ',
            (string) ($chunk['title'] ?? 'Untitled doc')));
        $content = trim((string) ($chunk['content'] ?? ''));
        if ($content === '') {
            continue;
        }
        $block = 'Source: ' . ($title !== '' ? $title : 'Untitled doc')
            . "\n" . $content . "\n\n";
        if (ai_docs_mb_len($out) + ai_docs_mb_len($block) > 6500) {
            $remaining = 6500 - ai_docs_mb_len($out);
            if ($remaining > 200) {
                $out .= rtrim(ai_docs_mb_sub($block, 0, $remaining))
                    . "\n[truncated]\n";
            }
            break;
        }
        $out .= $block;
    }
    return rtrim($out) . "\n";
}

/**
 * Top keywords across retrieved chunks (title + content), most frequent
 * first — handy for a local-template note when no AI key is available.
 *
 * @return string[]
 */
function ai_docs_keywords(array $chunks): array
{
    $counts = [];
    foreach ($chunks as $chunk) {
        $text = (string) ($chunk['title'] ?? '') . ' '
            . (string) ($chunk['content'] ?? '');
        foreach (ai_docs_tokenize($text, 200) as $keyword) {
            $counts[$keyword] = ($counts[$keyword] ?? 0) + 1;
        }
    }
    // Tokenize dedupes per chunk, so counts = chunk frequency; add raw
    // frequency as a secondary signal via a second pass.
    foreach ($chunks as $chunk) {
        $lower = ai_docs_lower((string) ($chunk['content'] ?? ''));
        foreach (array_keys($counts) as $keyword) {
            $counts[$keyword] += substr_count($lower, $keyword) / 10.0;
        }
    }
    arsort($counts);
    return array_slice(array_keys($counts), 0, 10);
}

/* -------------------------------------------------------------- URL fetch */

/** True only for globally routable public IPs (v4 and v6). */
function ai_docs_ip_is_public(string $ip): bool
{
    $packed = @inet_pton($ip);
    if ($packed === false) {
        return false;
    }
    $isV6 = str_contains($ip, ':');

    // filter_var reserved/private ranges first.
    $flags = ($isV6 ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4)
        | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
    if (filter_var($ip, FILTER_VALIDATE_IP, $flags) === false) {
        return false;
    }

    // Manual CIDR blocklist for ranges filter_var lets through
    // (CGNAT, documentation, NAT64, discard, ...). 198.18.0.0/15
    // (benchmarking) is intentionally NOT blocked: fake-IP DNS proxies
    // commonly map public hostnames into that range, and filter_var
    // treats it as public; it is not RFC1918/loopback/link-local.
    $blocked = $isV6
        ? ['::/128', '::1/128', '64:ff9b::/96', '100::/64',
           '2001:db8::/32', 'fc00::/7', 'fe80::/10', 'ff00::/8']
        : ['0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8',
           '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24',
           '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16',
           '198.51.100.0/24', '203.0.113.0/24',
           '224.0.0.0/4', '240.0.0.0/4'];
    foreach ($blocked as $cidr) {
        [$network, $prefix] = explode('/', $cidr);
        $networkPacked = @inet_pton($network);
        if ($networkPacked === false
            || strlen($networkPacked) !== strlen($packed)) {
            continue;
        }
        $prefix = (int) $prefix;
        $fullBytes = intdiv($prefix, 8);
        $restBits = $prefix % 8;
        if ($fullBytes > 0
            && substr($packed, 0, $fullBytes)
                !== substr($networkPacked, 0, $fullBytes)) {
            continue;
        }
        if ($restBits === 0) {
            return false;
        }
        $mask = (0xFF << (8 - $restBits)) & 0xFF;
        if ((ord($packed[$fullBytes]) & $mask)
            === (ord($networkPacked[$fullBytes]) & $mask)) {
            return false;
        }
    }
    return true;
}

/**
 * Validate a URL for fetching and resolve its host.
 * Returns [error|null, parts, publicIps]. Every resolved address must be
 * public — a host resolving to a mix of public and private IPs is blocked
 * outright (rebinding defence).
 *
 * @return array{0:?string,1:array,2:string[]}
 */
function ai_docs_validate_url(string $url): array
{
    $parts = parse_url(trim($url));
    if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
        return ['Please enter a full http:// or https:// URL.', [], []];
    }
    $scheme = strtolower((string) $parts['scheme']);
    if (!in_array($scheme, ['http', 'https'], true)) {
        return ['Only http:// and https:// URLs can be imported.', [], []];
    }
    if (isset($parts['user']) || isset($parts['pass'])) {
        return ['URLs with a username or password cannot be imported.', [], []];
    }
    $defaultPort = $scheme === 'https' ? 443 : 80;
    $port = (int) ($parts['port'] ?? $defaultPort);
    if ($port !== $defaultPort) {
        // Non-default ports are how internal services get probed.
        return ['Only standard web ports (80/443) can be imported.', [], []];
    }
    $parts['scheme'] = $scheme;
    $parts['port'] = $port;

    $host = strtolower(trim((string) $parts['host'], "[] \t\n\r\0\x0B."));
    if ($host === '' || $host === 'localhost'
        || str_ends_with($host, '.localhost')
        || str_ends_with($host, '.local')
        || str_ends_with($host, '.internal')
        || $host === 'metadata.google.internal') {
        return ['That URL cannot be imported.', [], []];
    }
    // Internationalized names: convert when possible, else refuse.
    if (preg_match('/[^\x00-\x7F]/', $host)) {
        if (function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if (!is_string($ascii) || $ascii === '') {
                return ['That URL cannot be imported.', [], []];
            }
            $host = strtolower($ascii);
        } else {
            return ['That URL cannot be imported.', [], []];
        }
    }
    $parts['host'] = $host;

    $isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
    if (!$isIp && !str_contains($host, '.')) {
        return ['That URL cannot be imported.', [], []]; // single-label host
    }

    $ips = [];
    if ($isIp) {
        $ips[] = $host;
    } else {
        $v4 = gethostbynamel($host);
        if (is_array($v4)) {
            $ips = array_merge($ips, $v4);
        }
        if (function_exists('dns_get_record')) {
            $aaaa = @dns_get_record($host, DNS_AAAA);
            if (is_array($aaaa)) {
                foreach ($aaaa as $record) {
                    if (!empty($record['ipv6'])) {
                        $ips[] = (string) $record['ipv6'];
                    }
                }
            }
            $a = @dns_get_record($host, DNS_A);
            if (is_array($a)) {
                foreach ($a as $record) {
                    if (!empty($record['ip'])) {
                        $ips[] = (string) $record['ip'];
                    }
                }
            }
        }
        $ips = array_values(array_unique($ips));
    }

    if ($ips === []) {
        return ['That host could not be resolved. Check the URL and try again.',
                [], []];
    }
    foreach ($ips as $ip) {
        if (!ai_docs_ip_is_public($ip)) {
            return ['That URL cannot be imported.', [], []];
        }
    }
    return [null, $parts, $ips];
}

/** Resolve a possibly-relative redirect Location against the current URL. */
function ai_docs_resolve_redirect(string $baseUrl, string $location): string
{
    $location = trim($location);
    if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $location)) {
        return $location;
    }
    $base = parse_url($baseUrl);
    if ($base === false || empty($base['host'])) {
        return $location;
    }
    $origin = $base['scheme'] . '://' . $base['host']
        . (isset($base['port']) ? ':' . $base['port'] : '');
    if (str_starts_with($location, '//')) {
        return $base['scheme'] . ':' . $location;
    }
    if (str_starts_with($location, '/')) {
        return $origin . $location;
    }
    if (str_starts_with($location, '?')) {
        return $origin . ($base['path'] ?? '/') . $location;
    }
    $dir = preg_replace('#/[^/]*$#', '/', (string) ($base['path'] ?? '/'));
    return $origin . $dir . $location;
}

/**
 * Fetch a public web page as plain text for doc import (SSRF-guarded —
 * see the file header for the full list of defences).
 *
 * Redirects are followed manually (max 3), re-validating scheme, host and
 * resolved IPs on every hop, so a public URL cannot bounce the fetcher
 * onto a private address. 10s total timeout, 2MB body cap, HTML is
 * reduced to text (script/style removed, tags stripped, entities decoded)
 * and the page <title> is returned when present.
 *
 * @return array{ok:bool,text:string,title:string,error:?string}
 */
function ai_docs_fetch_url(string $url): array
{
    $fail = static fn(string $error): array =>
        ['ok' => false, 'text' => '', 'title' => '', 'error' => $error];

    $current = trim($url);
    $deadline = time() + 10;
    $body = '';
    $contentType = '';

    for ($hop = 0; $hop <= 3; $hop++) {
        [$error, $parts, $ips] = ai_docs_validate_url($current);
        if ($error !== null) {
            return $fail($error);
        }
        $remaining = $deadline - time();
        if ($remaining <= 0) {
            return $fail('That page took too long to load. Please try again.');
        }

        $status = 0;
        $headers = [];
        $body = '';

        if (function_exists('curl_init')) {
            $ch = curl_init($current);
            if ($ch === false) {
                return $fail('Could not fetch that URL.');
            }
            $options = [
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_FOLLOWLOCATION => false, // manual, re-validated hops
                CURLOPT_CONNECTTIMEOUT => min(5, $remaining),
                CURLOPT_TIMEOUT => $remaining,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_HTTPHEADER => [
                    'Accept: text/html, text/plain, text/markdown, '
                        . 'application/xhtml+xml;q=0.9, */*;q=0.1',
                    'User-Agent: Its2PawanAIBuilder/1.0 (doc import)',
                ],
                CURLOPT_HEADERFUNCTION =>
                    static function ($ch, string $line) use (&$headers): int {
                        $headers[] = trim($line);
                        return strlen($line);
                    },
                CURLOPT_WRITEFUNCTION =>
                    static function ($ch, string $chunk) use (&$body): int {
                        $body .= $chunk;
                        // Abort the transfer as soon as the cap is exceeded.
                        return strlen($body) > ai_docs_max_bytes()
                            ? 0 : strlen($chunk);
                    },
            ];
            // Pin the validated IP so DNS cannot rebind between the check
            // and the connect (TLS still verifies against the hostname).
            $host = (string) $parts['host'];
            if (filter_var($host, FILTER_VALIDATE_IP) === false && $ips !== []) {
                $options[CURLOPT_RESOLVE] = [
                    $host . ':' . (int) $parts['port'] . ':' . $ips[0],
                ];
            }
            curl_setopt_array($ch, $options);
            $ok = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $contentType = strtolower((string) curl_getinfo(
                $ch, CURLINFO_CONTENT_TYPE));
            $curlError = curl_error($ch);
            curl_close($ch);

            if (strlen($body) > ai_docs_max_bytes()) {
                return $fail('That page is too large. Docs can be at most 2MB.');
            }
            if ($ok === false && $status === 0) {
                return $fail('Could not fetch that URL.'
                    . ($curlError !== '' ? ' Please check it and try again.' : ''));
            }
        } else {
            // Stream fallback (no IP pinning possible — validation above
            // still applies; curl is strongly preferred in production).
            $context = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'header' => "Accept: text/html, text/plain, */*;q=0.1\r\n"
                        . "User-Agent: Its2PawanAIBuilder/1.0 (doc import)\r\n",
                    'timeout' => $remaining,
                    'ignore_errors' => true,
                    'follow_location' => 0,
                    'max_redirects' => 1,
                ],
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);
            $handle = @fopen($current, 'rb', false, $context);
            if ($handle === false) {
                return $fail('Could not fetch that URL. '
                    . 'Please check it and try again.');
            }
            $meta = stream_get_meta_data($handle);
            $headers = array_map('strval', $meta['wrapper_data'] ?? []);
            $body = (string) stream_get_contents(
                $handle, ai_docs_max_bytes() + 1);
            fclose($handle);
            if (strlen($body) > ai_docs_max_bytes()) {
                return $fail('That page is too large. Docs can be at most 2MB.');
            }
            foreach ($headers as $line) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                    $status = (int) $m[1];
                }
                if (stripos($line, 'Content-Type:') === 0) {
                    $contentType = strtolower(trim(substr($line, 13)));
                }
            }
        }

        if (in_array($status, [301, 302, 303, 307, 308], true)) {
            $location = '';
            foreach ($headers as $line) {
                if (stripos($line, 'Location:') === 0) {
                    $location = trim(substr($line, 9));
                }
            }
            if ($location === '') {
                return $fail('That page redirected without a destination.');
            }
            if ($hop === 3) {
                return $fail('That page redirected too many times.');
            }
            $current = ai_docs_resolve_redirect($current, $location);
            continue; // next hop re-validates everything
        }

        if ($status < 200 || $status >= 300) {
            return $fail('That page answered HTTP ' . $status
                . '. Check the URL and try again.');
        }
        break;
    }

    // Only text-like responses become docs.
    $mime = trim(explode(';', $contentType)[0]);
    if ($mime !== ''
        && !str_starts_with($mime, 'text/')
        && !in_array($mime, ['application/xhtml+xml', 'application/xml',
                             'application/json'], true)) {
        return $fail('That URL is not a text page ('
            . ($mime !== '' ? $mime : 'unknown type')
            . '). Upload the file instead.');
    }

    // Charset conversion to UTF-8 when declared.
    $charset = '';
    if (preg_match('/charset=([A-Za-z0-9._-]+)/i', $contentType, $m)) {
        $charset = $m[1];
    } elseif (preg_match('/<meta[^>]+charset=["\']?([A-Za-z0-9._-]+)/i',
            substr($body, 0, 4096), $m)) {
        $charset = $m[1];
    }
    if ($charset !== '' && strcasecmp($charset, 'UTF-8') !== 0
        && function_exists('mb_convert_encoding')) {
        try {
            $converted = mb_convert_encoding($body, 'UTF-8', $charset);
            if (is_string($converted)) {
                $body = $converted;
            }
        } catch (Throwable) {
            // Unknown charset label: fall through with raw bytes.
        }
    }

    $title = '';
    if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $body, $m)) {
        $title = trim((string) preg_replace('/\s+/u', ' ',
            html_entity_decode(strip_tags($m[1]),
                ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $title = ai_docs_mb_sub($title, 0, 200);
    }

    // HTML -> text: drop script/style/etc, block tags become line breaks.
    $text = (string) preg_replace(
        '#<(script|style|noscript|svg|iframe|form|nav|footer|header)\b[^>]*>'
        . '.*?</\1>#is', ' ', $body);
    $text = (string) preg_replace('#<!--.*?-->#s', ' ', $text);
    $text = (string) preg_replace(
        '#</(p|div|section|article|li|tr|h[1-6]|blockquote|pre)>#i',
        "\n\n", $text);
    $text = (string) preg_replace('#<br\s*/?>#i', "\n", $text);
    $text = strip_tags($text);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], $text);
    $lines = array_map(
        static fn(string $line): string =>
            trim((string) preg_replace('/[ \t]+/', ' ', $line)),
        explode("\n", $text)
    );
    $text = trim((string) preg_replace("/\n{3,}/", "\n\n",
        implode("\n", $lines)));

    if ($text === '') {
        return $fail('No readable text was found at that URL.');
    }
    if ($title === '') {
        $host = (string) (parse_url($current, PHP_URL_HOST) ?? '');
        $title = $host !== '' ? $host : 'Imported page';
    }
    return ['ok' => true, 'text' => $text, 'title' => $title, 'error' => null];
}
