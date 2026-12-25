<?php
declare(strict_types=1);

/**
 * Builder + project controllers.
 * Assumed routes (wire in the router):
 *   GET  /builder                          builder_new()
 *   POST /builder                          builder_create()
 *   GET  /projects/{id}                    project_show(id)        (?file=rel/path)
 *   POST /projects/{id}/save               project_file_save(id)
 *   POST /projects/{id}/checkpoint         project_checkpoint(id)
 *   POST /projects/{id}/rollback/{cid}     project_rollback(id, cid)
 *   GET  /projects/{id}/zip                project_zip(id)
 *   POST /projects/{id}/rename             project_rename(id)
 *   POST /projects/{id}/duplicate          project_duplicate(id)
 *   POST /projects/{id}/delete             project_delete(id)
 */

require_once __DIR__ . '/agent.php';

function builder_types(): array
{
    return [
        'paper-plugin' => ['label' => 'Paper Plugin', 'hint' => 'Minecraft Paper plugin (Java + Maven)'],
        'discord-js' => ['label' => 'Discord Bot (JS)', 'hint' => 'discord.js v14, slash + prefix, Components V2'],
        'discord-py' => ['label' => 'Discord Bot (Python)', 'hint' => 'discord.py hybrid commands'],
        'web-app' => ['label' => 'Web App', 'hint' => 'Responsive HTML / CSS / JS site'],
        'chrome-extension' => ['label' => 'Chrome Extension', 'hint' => 'Manifest V3 popup + service worker'],
    ];
}

function builder_cost(): int
{
    $cost = function_exists('env') ? env('GENERATION_COST', 10) : 10;
    return max(0, (int) $cost);
}

function builder_is_admin(array $user): bool
{
    return ($user['role'] ?? '') === 'admin' || !empty($user['is_admin']);
}

/** Fetch a project the current user may access, or redirect away. */
function builder_project_or_redirect(int $id): array
{
    $project = agent_project_row($id);
    $user = current_user();
    if ($project === null) {
        flash('Project not found.', 'error');
        redirect('/projects');
    }
    if ((int) $project['user_id'] !== (int) $user['id'] && !builder_is_admin($user)) {
        flash('You do not have access to that project.', 'error');
        redirect('/projects');
    }
    return $project;
}

function builder_require_post(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        flash('Invalid request method.', 'error');
        redirect('/builder');
    }
    csrf_check();
}

/** Recursive relative file list for the sandbox, sorted. */
function builder_file_tree(string $dir): array
{
    if (!is_dir($dir)) {
        return [];
    }
    $files = [];
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $file) {
        if ($file->isFile()) {
            $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));
        }
    }
    sort($files);
    return $files;
}

/* ------------------------------------------------------------------- builder */

function builder_new(): void
{
    require_login();
    $user = current_user();
    // Dashboard quick-create links here with ?prompt=…&type=website|bot|…
    $typeMap = ['website' => 'web-app', 'webapp' => 'web-app', 'bot' => 'discord-js',
        'tool' => 'web-app', 'other' => 'web-app'];
    $prefillType = (string) ($_GET['type'] ?? '');
    $prefillType = $typeMap[$prefillType] ?? (isset(builder_types()[$prefillType]) ? $prefillType : 'web-app');
    // Enabled custom AI docs visible to this user (own + global), if the
    // ai-docs core is loaded. Never let doc listing break the builder page.
    $aiDocs = [];
    if (function_exists('ai_docs_list_for_user')) {
        try {
            foreach ((array) ai_docs_list_for_user((int) $user['id'], '') as $doc) {
                if (!is_array($doc) || empty($doc['id'])) {
                    continue;
                }
                $enabled = $doc['enabled'] ?? $doc['is_enabled'] ?? true;
                if ($enabled) {
                    $aiDocs[] = $doc;
                }
            }
        } catch (Throwable) {
            $aiDocs = [];
        }
    }
    view('pages/builder', [
        'title' => 'AI Builder',
        'breadcrumbs' => [['label' => 'Dashboard', 'url' => '/dashboard'], ['label' => 'AI Builder']],
        'prefill_prompt' => mb_substr(trim((string) ($_GET['prompt'] ?? '')), 0, 4000),
        'prefill_type' => $prefillType,
        'mode' => ai_mode(),
        'credits' => (int) ($user['credits'] ?? 0),
        'cost' => builder_cost(),
        'types' => builder_types(),
        'quota' => agent_format_bytes(agent_quota_bytes()),
        'ai_docs' => $aiDocs,
    ]);
}

function builder_create(): void
{
    require_login();
    builder_require_post();
    $user = current_user();
    $userId = (int) $user['id'];

    if (function_exists('rate_limit')
        && rate_limit('builder_create:' . $userId, 10, 3600) === false) {
        flash('Too many generations — please wait a bit and try again.', 'error');
        redirect('/builder');
    }

    $name = trim((string) ($_POST['name'] ?? ''));
    $type = trim((string) ($_POST['type'] ?? ''));
    $prompt = trim((string) ($_POST['prompt'] ?? ''));
    if ($name === '' || mb_strlen($name) > 80) {
        flash('Give your project a name (max 80 characters).', 'error');
        redirect('/builder');
    }
    if (!isset(builder_types()[$type])) {
        flash('Pick a valid project type.', 'error');
        redirect('/builder');
    }
    if ($prompt === '' || mb_strlen($prompt) > 4000) {
        flash('Describe what to build (max 4000 characters).', 'error');
        redirect('/builder');
    }

    $ownAi = function_exists('get_user_ai_config') ? get_user_ai_config($userId) : null;
    $usingOwnKey = $ownAi !== null;
    if (function_exists('can_build')) {
        [$allowed, $reason] = can_build($userId, $usingOwnKey);
        if (!$allowed) {
            flash($reason . ' Add your own free API key at /settings/api-keys for unlimited builds, or upgrade your plan.', 'error');
            redirect('/builder');
        }
    }
    $cost = $usingOwnKey ? 0 : builder_cost();
    if ((int) ($user['credits'] ?? 0) < $cost) {
        flash("Not enough credits — a generation costs {$cost} credits.", 'error');
        redirect('/builder');
    }

    $stmt = db()->prepare(
        'INSERT INTO projects (user_id, name, type, prompt, mode, status, log) VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([$userId, $name, $type, $prompt, ai_mode(), 'queued', '']);
    $projectId = (int) db()->lastInsertId();

    if ($cost > 0 && add_credits($userId, -$cost, 'AI builder generation: ' . $name) === false) {
        $stmt = db()->prepare('DELETE FROM projects WHERE id = ?');
        $stmt->execute([$projectId]);
        flash('Not enough credits — a generation costs ' . $cost . ' credits.', 'error');
        redirect('/builder');
    }

    $GLOBALS['BYOK_AI_CONFIG'] = $ownAi;
    // Selected custom AI docs for this build (no projects column yet, so
    // pass via globals like BYOK; run_agent reads it in the same request).
    // Core retrieve() still filters out other users'/projects' docs.
    $aiDocIds = [];
    foreach ((array) ($_POST['ai_doc_ids'] ?? []) as $aiDocId) {
        $aiDocId = (int) $aiDocId;
        if ($aiDocId > 0 && !in_array($aiDocId, $aiDocIds, true)) {
            $aiDocIds[] = $aiDocId;
        }
    }
    $GLOBALS['AI_DOC_IDS'] = isset($_POST['ai_doc_ids_present']) ? $aiDocIds : null;
    $result = run_agent($projectId);
    if ($result['ok']) {
        flash('Project built and validated in your sandbox.', 'success');
    } else {
        if ($cost > 0) {
            add_credits($userId, $cost, 'Refund: generation failed for ' . $name);
        }
        flash('Build failed after auto-fix attempts — credits refunded. See the build log.', 'error');
    }
    redirect('/projects/' . $projectId);
}

/* ------------------------------------------------------------------- project */

function project_show(int $id): void
{
    require_login();
    $project = builder_project_or_redirect($id);
    $userId = (int) $project['user_id'];
    $filesDir = agent_sandbox_dir($userId, $id);
    $tree = builder_file_tree($filesDir);

    $selected = isset($_GET['file']) ? (string) $_GET['file'] : '';
    $content = null;
    if ($selected !== '') {
        $abs = agent_safe_path($userId, $id, $selected);
        if ($abs !== null && is_file($abs)) {
            $content = filesize($abs) <= 512 * 1024
                ? (string) file_get_contents($abs)
                : null;
            if ($content === null) {
                flash('That file is too large to edit in the browser.', 'error');
            }
        } else {
            flash('File not found in this sandbox.', 'error');
            $selected = '';
        }
    }

    $checkpoints = [];
    try {
        $stmt = db()->prepare(
            'SELECT * FROM checkpoints WHERE project_id = ? ORDER BY id DESC'
        );
        $stmt->execute([$id]);
        $checkpoints = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable) {
        $checkpoints = [];
    }

    $builds = [];
    try {
        $stmt = db()->prepare(
            'SELECT * FROM builds WHERE project_id = ? ORDER BY id DESC LIMIT 10'
        );
        $stmt->execute([$id]);
        $builds = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable) {
        $builds = [];
    }

    // README preview (server-rendered) + preview for a selected .md file.
    $readmeHtml = null;
    $readmePath = agent_safe_path($userId, $id, 'README.md');
    if ($readmePath !== null && is_file($readmePath) && function_exists('markdown_to_html')) {
        $readmeHtml = markdown_to_html((string) file_get_contents($readmePath));
    }
    $previewHtml = null;
    if ($content !== null && preg_match('/\.md$/i', $selected)
        && function_exists('markdown_to_html')) {
        $previewHtml = markdown_to_html($content);
    }

    $size = agent_sandbox_size($userId, $id);
    $quota = agent_quota_bytes();

    view('pages/project', [
        'title' => (string) $project['name'],
        'breadcrumbs' => [
            ['label' => 'Dashboard', 'url' => '/dashboard'],
            ['label' => 'Sandboxes'],
            ['label' => (string) $userId],
            ['label' => (string) $project['name']],
        ],
        'project' => $project,
        'tree' => $tree,
        'selected' => $selected,
        'content' => $content,
        'checkpoints' => $checkpoints,
        'builds' => $builds,
        'readme_html' => $readmeHtml,
        'preview_html' => $previewHtml,
        'sandbox_size' => $size,
        'sandbox_size_label' => agent_format_bytes($size),
        'quota' => $quota,
        'quota_label' => agent_format_bytes($quota),
        'quota_percent' => $quota > 0 ? min(100, (int) round($size * 100 / $quota)) : 0,
        'breadcrumb' => ['Sandboxes', (string) $userId, (string) $project['name'] . ' (#' . $id . ')'],
    ]);
}

function project_file_save(int $id): void
{
    require_login();
    builder_require_post();
    $project = builder_project_or_redirect($id);
    $userId = (int) $project['user_id'];

    $rel = (string) ($_POST['file'] ?? '');
    $content = (string) ($_POST['content'] ?? '');
    $abs = agent_safe_path($userId, $id, $rel);
    if ($abs === null) {
        flash('Unsafe file path — save blocked.', 'error');
        redirect('/projects/' . $id);
    }

    // Quota: new total = current size - old file size + new content size.
    $oldSize = is_file($abs) ? (int) filesize($abs) : 0;
    $newTotal = agent_sandbox_size($userId, $id) - $oldSize + strlen($content);
    if ($newTotal > agent_quota_bytes()) {
        flash('Sandbox quota exceeded (' . agent_format_bytes(agent_quota_bytes())
            . ') — file not saved.', 'error');
        redirect('/projects/' . $id . '?file=' . urlencode($rel));
    }

    $parent = dirname($abs);
    if (!is_dir($parent) && !mkdir($parent, 0775, true)) {
        flash('Could not create the folder for that file.', 'error');
        redirect('/projects/' . $id);
    }
    if (file_put_contents($abs, $content) === false) {
        flash('Could not write the file.', 'error');
        redirect('/projects/' . $id . '?file=' . urlencode($rel));
    }
    create_checkpoint($id, 'edit: ' . $rel);
    flash('Saved ' . $rel . ' (checkpoint created).', 'success');
    redirect('/projects/' . $id . '?file=' . urlencode($rel));
}

function project_checkpoint(int $id): void
{
    require_login();
    builder_require_post();
    builder_project_or_redirect($id);
    $label = trim((string) ($_POST['label'] ?? ''));
    $checkpointId = create_checkpoint($id, $label !== '' ? mb_substr($label, 0, 80) : 'manual');
    flash(
        $checkpointId !== null ? 'Checkpoint created.' : 'Nothing to checkpoint yet.',
        $checkpointId !== null ? 'success' : 'error'
    );
    redirect('/projects/' . $id);
}

function project_rollback(int $id, int $checkpointId): void
{
    require_login();
    builder_require_post();
    builder_project_or_redirect($id);
    // Snapshot current state first so a rollback is itself reversible.
    create_checkpoint($id, 'before-rollback');
    $ok = rollback_checkpoint($id, $checkpointId);
    flash(
        $ok ? 'Rolled back to checkpoint #' . $checkpointId . '.' : 'Rollback failed.',
        $ok ? 'success' : 'error'
    );
    redirect('/projects/' . $id);
}

function project_zip(int $id): void
{
    require_login();
    $project = builder_project_or_redirect($id);
    $userId = (int) $project['user_id'];
    $filesDir = agent_sandbox_dir($userId, $id);
    $tree = builder_file_tree($filesDir);

    if (!class_exists('ZipArchive')) {
        flash('Zip support is not available on this server.', 'error');
        redirect('/projects/' . $id);
    }
    if ($tree === []) {
        flash('This sandbox is empty — nothing to download.', 'error');
        redirect('/projects/' . $id);
    }

    $tmp = tempnam(sys_get_temp_dir(), 'builder-zip-');
    $zip = new ZipArchive();
    if ($tmp === false || $zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        flash('Could not create the zip file.', 'error');
        redirect('/projects/' . $id);
    }
    foreach ($tree as $rel) {
        $abs = agent_safe_path($userId, $id, $rel);
        if ($abs !== null && is_file($abs)) {
            $zip->addFile($abs, $rel);
        }
    }
    $zip->close();

    $filename = gen_slug((string) $project['name']) . '.zip';
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . filesize($tmp));
    readfile($tmp);
    @unlink($tmp);
    exit;
}

function project_rename(int $id): void
{
    require_login();
    builder_require_post();
    builder_project_or_redirect($id);
    $name = trim((string) ($_POST['name'] ?? ''));
    if ($name === '' || mb_strlen($name) > 80) {
        flash('Name must be 1–80 characters.', 'error');
        redirect('/projects/' . $id);
    }
    $stmt = db()->prepare('UPDATE projects SET name = ? WHERE id = ?');
    $stmt->execute([$name, $id]);
    flash('Project renamed.', 'success');
    redirect('/projects/' . $id);
}

function project_duplicate(int $id): void
{
    require_login();
    builder_require_post();
    $project = builder_project_or_redirect($id);
    $user = current_user();
    $ownerId = (int) $project['user_id'];

    $stmt = db()->prepare(
        'INSERT INTO projects (user_id, name, type, prompt, mode, status, log) VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $ownerId,
        mb_substr((string) $project['name'] . ' copy', 0, 80),
        (string) $project['type'],
        (string) ($project['prompt'] ?? ''),
        (string) ($project['mode'] ?? ai_mode()),
        'ready',
        'Duplicated from project #' . $id . ' by user #' . (int) $user['id'],
    ]);
    $newId = (int) db()->lastInsertId();

    $from = agent_sandbox_dir($ownerId, $id);
    $to = agent_sandbox_dir($ownerId, $newId);
    if (is_dir($from)) {
        if (agent_dir_size($from) > agent_quota_bytes()) {
            $stmt = db()->prepare('DELETE FROM projects WHERE id = ?');
            $stmt->execute([$newId]);
            flash('Source sandbox exceeds the quota — copy skipped.', 'error');
            redirect('/projects/' . $id);
        }
        agent_copy_dir($from, $to);
        create_checkpoint($newId, 'duplicated');
    }
    flash('Project duplicated.', 'success');
    redirect('/projects/' . $newId);
}

function project_delete(int $id): void
{
    require_login();
    builder_require_post();
    $project = builder_project_or_redirect($id);
    $userId = (int) $project['user_id'];

    // Remove the whole project sandbox (files + checkpoints), guarded so
    // we only ever delete …/sandboxes/{user}/{project} itself.
    $projectRoot = dirname(agent_sandbox_dir($userId, $id));
    $expectedSuffix = '/' . $userId . '/' . $id;
    if (str_ends_with(str_replace('\\', '/', $projectRoot), $expectedSuffix)
        && is_dir($projectRoot)) {
        agent_delete_dir($projectRoot);
    }

    foreach (['checkpoints', 'builds'] as $table) {
        try {
            $stmt = db()->prepare("DELETE FROM {$table} WHERE project_id = ?");
            $stmt->execute([$id]);
        } catch (Throwable) {
            // Optional table — ignore.
        }
    }
    $stmt = db()->prepare('DELETE FROM projects WHERE id = ?');
    $stmt->execute([$id]);

    flash('Project and its sandbox deleted.', 'success');
    redirect('/projects');
}
