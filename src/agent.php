<?php
declare(strict_types=1);

/**
 * Build agent: plan → generate (AI or local template) → write into the
 * project sandbox → validate → auto-fix with local regeneration (max 3
 * attempts) → checkpoint → persist status/log + a builds-table record.
 *
 * Sandbox layout (helpers from core):
 *   storage/sandboxes/{user_id}/{project_id}/files/        <- sandbox_dir()
 *   storage/sandboxes/{user_id}/{project_id}/checkpoints/  <- sibling dir
 * Core helper signatures (src/helpers.php):
 *   sandbox_dir(int $userId, int $projectId): string   …/sandboxes/{uid}/{pid}
 *   project_files_dir(int $projectId, ?int $userId): string  sandbox + /files
 *   safe_sandbox_path(int $userId, int $projectId, string $rel): ?string
 *       (resolves relative to the sandbox root, so files use 'files/'.$rel)
 *   sandbox_size(int $userId, int $projectId): int     whole sandbox, bytes
 *   sandbox_quota_bytes(): int                         SANDBOX_QUOTA_MB env
 * Checkpoint snapshots live in {sandbox}/checkpoints/{checkpoint_id}/ —
 * the checkpoints table has no path column, the id is the folder name.
 */

require_once __DIR__ . '/generators.php';
require_once __DIR__ . '/ai.php';
require_once __DIR__ . '/validator.php';

/* ------------------------------------------------------------ sandbox utils */

function agent_sandbox_dir(int $userId, int $projectId): string
{
    if (function_exists('project_files_dir')) {
        return rtrim((string) project_files_dir($projectId, $userId), '/');
    }
    if (function_exists('sandbox_dir')) {
        return rtrim((string) sandbox_dir($userId, $projectId), '/') . '/files';
    }
    return dirname(__DIR__) . '/storage/sandboxes/' . $userId . '/' . $projectId . '/files';
}

/** Absolute path for $rel inside the sandbox, or null if it escapes. */
function agent_safe_path(int $userId, int $projectId, string $rel): ?string
{
    $rel = str_replace('\\', '/', trim($rel));
    if ($rel === '' || str_starts_with($rel, '/') || preg_match('#(^|/)\.\.(/|$)#', $rel)) {
        return null;
    }
    if (function_exists('safe_sandbox_path')) {
        // Core resolves relative to the sandbox root; files live under files/.
        $resolved = safe_sandbox_path($userId, $projectId, 'files/' . $rel);
        if (!is_string($resolved) || $resolved === '') {
            return null;
        }
        // Defence in depth: never trust a path outside the sandbox root,
        // whatever the helper returned.
        $root = agent_sandbox_dir($userId, $projectId);
        $normalised = str_replace('\\', '/', $resolved);
        if ($normalised !== $root && !str_starts_with($normalised, rtrim($root, '/') . '/')) {
            return null;
        }
        return $resolved;
    }
    return agent_sandbox_dir($userId, $projectId) . '/' . $rel;
}

function agent_quota_bytes(): int
{
    if (function_exists('sandbox_quota_bytes')) {
        return max(1, (int) sandbox_quota_bytes());
    }
    $bytes = function_exists('env') ? env('SANDBOX_QUOTA_BYTES', '') : '';
    if (is_numeric($bytes) && (int) $bytes > 0) {
        return (int) $bytes;
    }
    $mb = function_exists('env') ? env('SANDBOX_QUOTA_MB', 50) : 50;
    return max(1, (int) $mb) * 1024 * 1024;
}

function agent_sandbox_size(int $userId, int $projectId): int
{
    if (function_exists('sandbox_size')) {
        return max(0, (int) sandbox_size($userId, $projectId));
    }
    return agent_dir_size(agent_sandbox_dir($userId, $projectId));
}

function agent_dir_size(string $dir): int
{
    if (!is_dir($dir)) {
        return 0;
    }
    $size = 0;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $file) {
        if ($file->isFile()) {
            $size += $file->getSize();
        }
    }
    return $size;
}

function agent_format_bytes(int $bytes): string
{
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    if ($bytes < 1024 * 1024) {
        return round($bytes / 1024, 1) . ' KB';
    }
    return round($bytes / (1024 * 1024), 2) . ' MB';
}

function agent_copy_dir(string $from, string $to): bool
{
    if (!is_dir($from)) {
        return false;
    }
    if (!is_dir($to) && !mkdir($to, 0775, true)) {
        return false;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($it as $item) {
        $dest = $to . '/' . substr($item->getPathname(), strlen($from) + 1);
        if ($item->isDir()) {
            if (!is_dir($dest) && !mkdir($dest, 0775, true)) {
                return false;
            }
        } elseif (!copy($item->getPathname(), $dest)) {
            return false;
        }
    }
    return true;
}

/** Delete everything inside $dir but keep $dir itself. */
function agent_clear_dir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
}

/** Recursively delete $dir itself. Caller must have guarded the path. */
function agent_delete_dir(string $dir): void
{
    agent_clear_dir($dir);
    @rmdir($dir);
}

/* ------------------------------------------------------------------ DB bits */

function agent_project_row(int $projectId): ?array
{
    $stmt = db()->prepare('SELECT * FROM projects WHERE id = ?');
    $stmt->execute([$projectId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

function agent_update_project(int $projectId, string $status, array $log): void
{
    try {
        $stmt = db()->prepare(
            'UPDATE projects SET status = ?, log = ?, mode = ?, updated_at = datetime(\'now\') WHERE id = ?'
        );
        $stmt->execute([$status, implode("\n", $log), ai_mode(), $projectId]);
    } catch (Throwable) {
        try {
            $stmt = db()->prepare('UPDATE projects SET status = ?, log = ? WHERE id = ?');
            $stmt->execute([$status, implode("\n", $log), $projectId]);
        } catch (Throwable) {
            // Status/log columns are part of the contract; never crash a
            // build just because persisting the log failed.
        }
    }
}

function agent_insert_build(int $projectId, string $mode, string $status, array $log): void
{
    // builds table is optional — record the run only if it exists.
    try {
        $stmt = db()->prepare(
            'INSERT INTO builds (project_id, mode, status, log) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$projectId, $mode, $status, implode("\n", $log)]);
    } catch (Throwable) {
        // Table/columns not present yet: silently skip.
    }
}

/* --------------------------------------------------------------- checkpoints */

function agent_checkpoints_dir(int $userId, int $projectId): string
{
    return dirname(agent_sandbox_dir($userId, $projectId)) . '/checkpoints';
}

/**
 * Snapshot the current sandbox files. Returns the checkpoint id, or null
 * when there is nothing to snapshot / the snapshot failed.
 */
function create_checkpoint(int $projectId, string $label): ?int
{
    $project = agent_project_row($projectId);
    if ($project === null) {
        return null;
    }
    $userId = (int) $project['user_id'];
    $filesDir = agent_sandbox_dir($userId, $projectId);
    if (!is_dir($filesDir) || agent_dir_size($filesDir) === 0) {
        // Still allow an empty snapshot dir so rollback semantics hold,
        // but only if the files dir exists at all.
        if (!is_dir($filesDir)) {
            return null;
        }
    }
    try {
        $stmt = db()->prepare(
            'INSERT INTO checkpoints (project_id, label) VALUES (?, ?)'
        );
        $stmt->execute([$projectId, $label]);
        $checkpointId = (int) db()->lastInsertId();
    } catch (Throwable) {
        return null;
    }
    $dest = agent_checkpoints_dir($userId, $projectId) . '/' . $checkpointId;
    if (!agent_copy_dir($filesDir, $dest)) {
        try {
            $stmt = db()->prepare('DELETE FROM checkpoints WHERE id = ?');
            $stmt->execute([$checkpointId]);
        } catch (Throwable) {
        }
        return null;
    }
    return $checkpointId;
}

function rollback_checkpoint(int $projectId, int $checkpointId): bool
{
    $project = agent_project_row($projectId);
    if ($project === null) {
        return false;
    }
    try {
        $stmt = db()->prepare('SELECT * FROM checkpoints WHERE id = ? AND project_id = ?');
        $stmt->execute([$checkpointId, $projectId]);
        $checkpoint = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        return false;
    }
    if (!is_array($checkpoint)) {
        return false;
    }
    $userId = (int) $project['user_id'];
    $checkpointsRoot = agent_checkpoints_dir($userId, $projectId);
    $source = isset($checkpoint['path']) && is_string($checkpoint['path']) && $checkpoint['path'] !== ''
        ? $checkpoint['path']
        : $checkpointsRoot . '/' . $checkpointId;
    // The snapshot must live inside this project's checkpoints root.
    if ($source === null || !is_dir($source)
        || !str_starts_with(str_replace('\\', '/', $source), rtrim($checkpointsRoot, '/') . '/')) {
        return false;
    }
    $filesDir = agent_sandbox_dir($userId, $projectId);
    if (!is_dir($filesDir) && !mkdir($filesDir, 0775, true)) {
        return false;
    }
    agent_clear_dir($filesDir);
    return agent_copy_dir($source, $filesDir);
}

/* -------------------------------------------------------------------- agent */

/**
 * Write $files (path => content) into the sandbox, replacing current
 * contents. Returns [bool $ok, string[] $log].
 */
function agent_write_files(int $userId, int $projectId, array $files): array
{
    $log = [];
    $total = 0;
    foreach ($files as $content) {
        $total += strlen((string) $content);
    }
    $quota = agent_quota_bytes();
    // sandbox_size() counts checkpoints too; they keep using quota.
    $overhead = max(0, agent_sandbox_size($userId, $projectId)
        - agent_dir_size(agent_sandbox_dir($userId, $projectId)));
    if ($total + $overhead > $quota) {
        $log[] = 'FAIL sandbox quota exceeded: generated '
            . agent_format_bytes($total) . ' > quota ' . agent_format_bytes($quota);
        return [false, $log];
    }
    $filesDir = agent_sandbox_dir($userId, $projectId);
    if (!is_dir($filesDir) && !mkdir($filesDir, 0775, true)) {
        $log[] = 'FAIL could not create sandbox directory';
        return [false, $log];
    }
    agent_clear_dir($filesDir);
    foreach ($files as $rel => $content) {
        $abs = agent_safe_path($userId, $projectId, (string) $rel);
        if ($abs === null) {
            $log[] = "SKIP unsafe path rejected: {$rel}";
            continue;
        }
        $parent = dirname($abs);
        if (!is_dir($parent) && !mkdir($parent, 0775, true)) {
            $log[] = "FAIL could not create directory for {$rel}";
            return [false, $log];
        }
        if (file_put_contents($abs, (string) $content) === false) {
            $log[] = "FAIL could not write {$rel}";
            return [false, $log];
        }
        $log[] = "WROTE {$rel} (" . agent_format_bytes(strlen((string) $content)) . ')';
    }
    return [true, $log];
}

/**
 * Full build for a project row. Returns ['ok'=>bool,'mode'=>string,'log'=>string[]].
 */
function run_agent(int $projectId): array
{
    $project = agent_project_row($projectId);
    if ($project === null) {
        return ['ok' => false, 'mode' => ai_mode(), 'log' => ['FAIL project not found']];
    }
    $userId = (int) $project['user_id'];
    $type = (string) ($project['type'] ?? 'web-app');
    $name = (string) ($project['name'] ?? 'My Project');
    $prompt = (string) ($project['prompt'] ?? '');
    $mode = ai_mode();
    $testMode = function_exists('test_mode_enabled')
        ? (bool) test_mode_enabled()
        : in_array(
            strtolower(trim((string) ($_ENV['TEST_MODE'] ?? getenv('TEST_MODE') ?: ''))),
            ['1', 'true', 'yes', 'on'],
            true
        );

    $log = [];
    $log[] = "Plan: generate a {$type} project named \"{$name}\" (mode: {$mode}).";
    if ($testMode) {
        // Verbose diagnostics for admin test builds. Provider/model/host
        // only — never an API key. Gateway sandbox on/off is a Site
        // Settings / Env Manager control, not an agent decision.
        $byok = is_array($GLOBALS['BYOK_AI_CONFIG'] ?? null) ? $GLOBALS['BYOK_AI_CONFIG'] : [];
        $provider = trim((string) ($byok['provider_name'] ?? $byok['provider_slug'] ?? ''));
        $model = trim((string) ($byok['model'] ?? ''));
        $baseUrl = trim((string) ($byok['base_url'] ?? ''));
        if ($provider === '') {
            $provider = $mode === 'local-template' ? 'local template (no AI provider)' : 'site AI key';
        }
        if ($model === '' && $mode !== 'local-template') {
            $model = function_exists('env') ? (string) env('AI_MODEL', 'gpt-4o-mini') : 'gpt-4o-mini';
        }
        if ($baseUrl === '' && $mode !== 'local-template') {
            $baseUrl = function_exists('env') ? (string) env('AI_BASE_URL', 'https://api.openai.com/v1') : '';
        }
        $host = $baseUrl !== '' ? (string) (parse_url($baseUrl, PHP_URL_HOST) ?? '') : '';
        $log[] = 'TEST MODE: verbose build logging enabled.';
        $log[] = "TEST MODE: mode={$mode} type={$type} project_id={$projectId} user_id={$userId}";
        $log[] = 'TEST MODE: provider=' . $provider
            . ($model !== '' ? " model={$model}" : '')
            . ($host !== '' ? " host={$host}" : '')
            . (!empty($byok['adapter']) ? ' adapter=' . (string) $byok['adapter'] : '');
    }

    // Custom AI docs: retrieve the chunks most relevant to this prompt
    // (selection passed via globals by builder_create, BYOK-style).
    $docsContext = '';
    $docsKeywords = [];
    $docsTitles = [];
    if (function_exists('ai_docs_retrieve')) {
        try {
            $selectedDocIds = $GLOBALS['AI_DOC_IDS'] ?? null;
            $chunks = (array) ai_docs_retrieve($userId, $projectId, $prompt, $selectedDocIds);
        } catch (Throwable) {
            $chunks = [];
        }
        if ($chunks === []) {
            $log[] = 'Custom docs: none selected/enabled';
        } else {
            foreach ($chunks as $chunk) {
                $docsTitles[(int) ($chunk['doc_id'] ?? 0)] = (string) ($chunk['title'] ?? 'Untitled doc');
            }
            $log[] = 'Custom docs: ' . count($chunks) . ' chunk(s) from '
                . count($docsTitles) . ' doc(s)';
            foreach ($chunks as $chunk) {
                $log[] = 'Custom doc source: ' . (string) ($chunk['title'] ?? 'Untitled doc')
                    . ' (chunk ' . (int) ($chunk['chunk_index'] ?? 0)
                    . ', score ' . (is_numeric($chunk['score'] ?? null)
                        ? rtrim(rtrim(number_format((float) $chunk['score'], 3, '.', ''), '0'), '.')
                        : (string) ($chunk['score'] ?? '0')) . ')';
            }
            if (function_exists('ai_docs_context_string')) {
                try {
                    $docsContext = (string) ai_docs_context_string($chunks);
                } catch (Throwable) {
                    $docsContext = '';
                }
            }
            if (function_exists('ai_docs_keywords')) {
                try {
                    $docsKeywords = array_values(array_filter(array_map(
                        static fn ($kw): string => trim((string) $kw),
                        (array) ai_docs_keywords($chunks)
                    )));
                } catch (Throwable) {
                    $docsKeywords = [];
                }
            }
        }
    }
    if ($testMode) {
        $log[] = 'TEST MODE: docs titles=['
            . ($docsTitles !== [] ? implode(', ', array_values($docsTitles)) : 'none') . ']'
            . ' keywords=[' . ($docsKeywords !== [] ? implode(', ', $docsKeywords) : 'none') . ']'
            . ' context_chars=' . strlen($docsContext);
    }
    $log[] = 'Sandbox: storage/sandboxes/' . $userId . '/' . $projectId . '/files'
        . ' (quota ' . agent_format_bytes(agent_quota_bytes()) . ')';
    agent_update_project($projectId, 'building', $log);

    // Snapshot whatever is already there before overwriting it.
    $filesDir = agent_sandbox_dir($userId, $projectId);
    if (is_dir($filesDir) && agent_dir_size($filesDir) > 0) {
        if (create_checkpoint($projectId, 'before-rebuild') !== null) {
            $log[] = 'Checkpoint created: before-rebuild';
        }
    }

    $ok = false;
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $log[] = "Attempt {$attempt}/3: generating files…";
        $files = null;
        if ($attempt === 1 && in_array($mode, ['ai', 'byok'], true)) {
            $files = ai_generate($type, $name, $prompt, $docsContext);
            $log[] = $files !== null
                ? 'AI generation succeeded (' . count($files) . ' files).'
                : 'AI generation unavailable/failed — falling back to local template.';
        }
        if ($files === null) {
            // Local templates scan the prompt for commands/features, so feed
            // them the custom-doc keywords + titles alongside the request.
            $localPrompt = $prompt;
            if ($docsKeywords !== [] || $docsTitles !== []) {
                $localPrompt .= "\nCustom doc keywords: " . implode(' ', $docsKeywords)
                    . "\nCustom docs: " . implode(', ', array_values($docsTitles));
                if ($attempt === 1) {
                    $log[] = 'Local template mode: custom doc keywords used: '
                        . ($docsKeywords !== [] ? implode(', ', $docsKeywords) : '(doc titles only)');
                }
            }
            $files = generate_local_project($type, $name, $localPrompt);
            if ($attempt > 1) {
                $log[] = 'Auto-fix: regenerated from local template.';
            }
        }

        if ($testMode) {
            $paths = array_keys(is_array($files) ? $files : []);
            sort($paths, SORT_STRING);
            $log[] = "TEST MODE: attempt {$attempt} generated " . count($paths)
                . ' file(s): ' . ($paths !== [] ? implode(', ', $paths) : '(none)');
        }
        [$wrote, $writeLog] = agent_write_files($userId, $projectId, $files);
        $log = array_merge($log, $writeLog);
        if (!$wrote) {
            continue;
        }

        $result = validate_project($type, $filesDir);
        $log = array_merge($log, $result['log']);
        if ($testMode) {
            $fails = array_values(array_filter(
                (array) $result['log'],
                static fn ($line): bool => str_starts_with((string) $line, 'FAIL')
            ));
            $log[] = "TEST MODE: validation attempt {$attempt} "
                . (!empty($result['ok']) ? 'OK' : 'FAILED')
                . ' (' . count((array) $result['log']) . ' check line(s), '
                . count($fails) . ' failure(s)'
                . ($fails !== [] ? ': ' . implode(' | ', $fails) : '') . ')';
        }
        if ($result['ok']) {
            $ok = true;
            break;
        }
        $log[] = $attempt < 3
            ? 'Validation failed — auto-fixing with a fresh local generation…'
            : 'Validation failed after 3 attempts.';
    }

    if ($ok) {
        $checkpointId = create_checkpoint($projectId, 'build-' . date('Y-m-d H:i'));
        $log[] = $checkpointId !== null
            ? "Checkpoint created (#{$checkpointId})."
            : 'Checkpoint skipped (nothing to snapshot or DB unavailable).';
        $log[] = 'Sandbox size: ' . agent_format_bytes(agent_sandbox_size($userId, $projectId))
            . ' / ' . agent_format_bytes(agent_quota_bytes());
        $log[] = 'Build complete.';
    }

    $status = $ok ? 'ready' : 'failed';
    agent_update_project($projectId, $status, $log);
    agent_insert_build($projectId, $mode, $status, $log);

    return ['ok' => $ok, 'mode' => $mode, 'log' => $log];
}
