<?php
/**
 * Its2Pawan AI Builder — AI Docs controllers (knowledge documents for the
 * builder: upload / paste / import-from-URL, preview, toggle, delete,
 * reindex, plus the admin global-docs section).
 *
 * Routes (wired by the router):
 *   GET  /ai-docs                          page_ai_docs()
 *   POST /ai-docs/upload                   ai_docs_upload()
 *   POST /ai-docs/paste                    ai_docs_paste()
 *   POST /ai-docs/import-url               ai_docs_import_url()
 *   GET  /ai-docs/{id}                     ai_docs_preview(id)      (?q=search)
 *   POST /ai-docs/{id}/toggle              ai_docs_toggle(id)
 *   POST /ai-docs/{id}/delete              ai_docs_delete_handler(id)  (*)
 *                                          (alias: ai_docs_delete_handle)
 *   POST /ai-docs/{id}/reindex             ai_docs_reindex(id)
 *   GET  /admin/ai-docs                    admin_ai_docs()
 *   POST /admin/ai-docs/upload             admin_ai_docs_upload()
 *   POST /admin/ai-docs/paste              admin_ai_docs_paste()
 *   POST /admin/ai-docs/import-url         admin_ai_docs_import_url()
 *   POST /admin/ai-docs/{id}/toggle        admin_ai_docs_toggle(id)
 *   POST /admin/ai-docs/{id}/delete        admin_ai_docs_delete(id)
 *   POST /admin/ai-docs/{id}/reindex       admin_ai_docs_reindex(id)
 *
 * (*) The delete handler cannot be named ai_docs_delete(): the core library
 * src/ai_docs.php already defines ai_docs_delete(id) (the actual deletion),
 * so a same-named handler would be a fatal redeclaration — and wiring the
 * route to the core function would bypass login/CSRF/ownership checks.
 * Wire the user delete route to ai_docs_delete_handler() instead (alias
 * ai_docs_delete_handle() also provided). NOTE: a handler-fallback route
 * list like ['ai_docs_delete', 'ai_docs_delete_handle'] is UNSAFE here —
 * the router picks the first existing function, i.e. the core delete,
 * bypassing every check. The handler name must come first / alone.
 * (If the core delete ever gets renamed, a conditional ai_docs_delete()
 * handler alias is defined at the bottom of this file.)
 *
 * Core API used (src/ai_docs.php, built in parallel — guarded with
 * function_exists where sensible so this file never fatals without it):
 *   ai_docs_ensure_schema(), ai_docs_list_for_user(uid, search),
 *   ai_docs_get(id), ai_docs_can_access(doc, uid, isAdmin),
 *   ai_docs_create(uid, data, content) => [ok, id, error],
 *   ai_docs_validate_upload(file) => [ok, error, ext, mime],
 *   ai_docs_extract_text(bytes, ext) => [ok, text, error],
 *   ai_docs_fetch_url(url) => [ok, text, title, error],
 *   ai_docs_delete(id), ai_docs_set_enabled(id, bool),
 *   ai_docs_index_doc(id) => [ok, chunks, error],
 *   ai_docs_user_quota(uid), ai_docs_count_user(uid),
 *   ai_docs_max_bytes(), ai_docs_allowed_extensions(),
 *   ai_docs_safe_path(...) (optional, preview only).
 *
 * Security: login required for user pages, admin required for /admin/*;
 * every mutation is POST + CSRF checked (builder pattern); users can only
 * modify their own non-global docs — global docs change only via the
 * admin routes. Admin docs are scope=global, source_type=admin and bypass
 * the per-user quota.
 */

declare(strict_types=1);

// bootstrap.php only auto-loads controllers_*.php, so pull in the AI Docs
// core explicitly (require_once — safe if bootstrap learns to load it).
if (is_file(__DIR__ . '/ai_docs.php')) {
    require_once __DIR__ . '/ai_docs.php';
}

// Remember whether the core delete exists *before* the conditional handler
// alias at the bottom of this file could claim the name.
$GLOBALS['AI_DOCS_CORE_DELETE'] = function_exists('ai_docs_delete');

/* ---------------------------------------------------------------- helpers */

/** Own projects (id + name) for the scope=project picker. */
function ai_docs_user_projects(int $uid): array
{
    try {
        $stmt = db()->prepare(
            'SELECT id, name FROM projects WHERE user_id = ? ORDER BY name ASC, id ASC'
        );
        $stmt->execute([$uid]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable) {
        return [];
    }
    return array_map(
        static fn (array $row): array => [
            'id'   => (int) $row['id'],
            'name' => (string) $row['name'],
        ],
        $rows
    );
}

function ai_docs_ctrl_input(string $key, string $default = ''): string
{
    $value = $_POST[$key] ?? $_GET[$key] ?? $default;
    return is_string($value) ? trim($value) : $default;
}

/** POST + CSRF gate for every mutation (same pattern as controllers_builder). */
function ai_docs_ctrl_require_post(string $back): void
{
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
        flash('Invalid request method.', 'error');
        redirect($back);
    }
    if (csrf_check() === false) {
        flash('Your session expired. Please try again.', 'error');
        redirect($back);
    }
}

function ai_docs_ctrl_back(string $back, string $message, string $type = 'info'): void
{
    flash($message, $type);
    redirect($back);
}

/** Create the schema if the core is present; never fatal the page over it. */
function ai_docs_ctrl_ensure_schema(): void
{
    if (function_exists('ai_docs_ensure_schema')) {
        try {
            ai_docs_ensure_schema();
        } catch (Throwable) {
            // Core list/create calls below surface their own errors.
        }
    }
}

/** Mutations need the core library; bail out cleanly if it is missing. */
function ai_docs_ctrl_require_core(string $back): void
{
    ai_docs_ctrl_ensure_schema();
    if (!function_exists('ai_docs_create')) {
        ai_docs_ctrl_back($back, 'AI Docs are not available yet. Please try again later.', 'error');
    }
}

/**
 * Normalise a core result ([ok, id|chunks, error] assoc or numeric, bool,
 * or void) into ['ok' => bool, 'error' => string, 'id' => int, 'chunks' => int].
 */
function ai_docs_ctrl_result(mixed $result, string $fallbackError = 'Something went wrong. Please try again.'): array
{
    if ($result === null || $result === true) {
        return ['ok' => true, 'error' => '', 'id' => 0, 'chunks' => 0];
    }
    if ($result === false) {
        return ['ok' => false, 'error' => $fallbackError, 'id' => 0, 'chunks' => 0];
    }
    if (is_int($result)) {
        return ['ok' => $result > 0, 'error' => $result > 0 ? '' : $fallbackError,
                'id' => max(0, $result), 'chunks' => 0];
    }
    if (is_array($result)) {
        $ok = $result['ok'] ?? $result['success'] ?? $result[0] ?? false;
        $error = (string) ($result['error'] ?? $result['message'] ?? $result[2] ?? '');
        return [
            'ok'     => (bool) $ok,
            'error'  => $error !== '' ? $error : ($ok ? '' : $fallbackError),
            'id'     => (int) ($result['id'] ?? $result['doc_id'] ?? $result[1] ?? 0),
            'chunks' => (int) ($result['chunks'] ?? $result['chunk_count'] ?? 0),
        ];
    }
    return ['ok' => false, 'error' => $fallbackError, 'id' => 0, 'chunks' => 0];
}

function ai_docs_ctrl_max_bytes(): int
{
    if (function_exists('ai_docs_max_bytes')) {
        try {
            $max = (int) ai_docs_max_bytes();
            if ($max > 0) {
                return $max;
            }
        } catch (Throwable) {
        }
    }
    return 10 * 1024 * 1024;
}

/** Max upload size in MB for the views (int when whole, e.g. 10 not 10.0). */
function ai_docs_ctrl_max_mb(): int|float
{
    $mb = round(ai_docs_ctrl_max_bytes() / 1048576, 2);
    return $mb === floor($mb) ? (int) $mb : $mb;
}

function ai_docs_ctrl_extensions(): array
{
    if (function_exists('ai_docs_allowed_extensions')) {
        try {
            $exts = ai_docs_allowed_extensions();
            if (is_array($exts) && $exts !== []) {
                return array_values(array_map(
                    static fn ($ext): string => ltrim(strtolower((string) $ext), '.'),
                    $exts
                ));
            }
        } catch (Throwable) {
        }
    }
    return ['txt', 'md', 'pdf', 'docx', 'csv', 'json', 'html'];
}

/** Parse an enabled checkbox/select value; absent field uses $default. */
function ai_docs_ctrl_enabled(bool $default): bool
{
    if (!isset($_POST['enabled'])) {
        return $default;
    }
    $value = $_POST['enabled'];
    if (is_bool($value)) {
        return $value;
    }
    return in_array(strtolower(trim((string) $value)), ['1', 'on', 'true', 'yes'], true);
}

/**
 * Normalise the posted scope. User routes may never create global docs
 * (returns null then); admin routes always create global docs.
 */
function ai_docs_ctrl_scope(bool $adminSection): ?string
{
    if ($adminSection) {
        return 'global';
    }
    $scope = strtolower(ai_docs_ctrl_input('scope', 'user'));
    $scope = match ($scope) {
        '', 'private', 'personal', 'mine' => 'user',
        default => $scope,
    };
    return $scope === 'global' ? null : $scope;
}

function ai_docs_ctrl_doc_scope(array $doc): string
{
    $scope = strtolower(trim((string) ($doc['scope'] ?? '')));
    if ($scope !== '') {
        return $scope;
    }
    return !empty($doc['is_global']) ? 'global' : 'user';
}

/** Owner id of a doc row, or null when the row does not carry one. */
function ai_docs_ctrl_doc_owner(array $doc): ?int
{
    foreach (['user_id', 'owner_id', 'uid', 'created_by'] as $key) {
        if (isset($doc[$key]) && (int) $doc[$key] > 0) {
            return (int) $doc[$key];
        }
    }
    return null;
}

function ai_docs_ctrl_doc_enabled(array $doc): bool
{
    $value = $doc['enabled'] ?? $doc['is_enabled'] ?? 1;
    return !in_array($value, [0, '0', false, 'false', ''], true);
}

function ai_docs_ctrl_get_doc(int $id): ?array
{
    if ($id <= 0 || !function_exists('ai_docs_get')) {
        return null;
    }
    try {
        $doc = ai_docs_get($id);
    } catch (Throwable) {
        return null;
    }
    return is_array($doc) && $doc !== [] ? $doc : null;
}

function ai_docs_ctrl_can_access(array $doc, int $uid): bool
{
    if (function_exists('ai_docs_can_access')) {
        try {
            return (bool) ai_docs_can_access($doc, $uid, is_admin());
        } catch (Throwable) {
            return false;
        }
    }
    $owner = ai_docs_ctrl_doc_owner($doc);
    return is_admin()
        || ai_docs_ctrl_doc_scope($doc) === 'global'
        || ($owner !== null && $owner === $uid);
}

/**
 * Fetch a doc the current user may modify, or redirect away.
 * User routes: own docs only (admins too, for other users' docs), and
 * never global docs — those change only via the admin routes.
 * Admin routes: admin only (already enforced), any doc.
 */
function ai_docs_ctrl_doc_or_redirect(int $id, array $user, bool $adminSection): array
{
    $back = $adminSection ? '/admin/ai-docs' : '/ai-docs';
    $doc = ai_docs_ctrl_get_doc($id);
    if ($doc === null) {
        ai_docs_ctrl_back($back, 'That document was not found.', 'error');
    }
    if ($adminSection) {
        return $doc;
    }
    if (ai_docs_ctrl_doc_scope($doc) === 'global') {
        ai_docs_ctrl_back(
            $back,
            'Global documents can only be changed from Admin → AI Docs.',
            'error'
        );
    }
    $uid = (int) $user['id'];
    $owner = ai_docs_ctrl_doc_owner($doc);
    $allowed = is_admin()
        || ($owner !== null && $owner === $uid)
        || ($owner === null && ai_docs_ctrl_can_access($doc, $uid));
    if (!$allowed) {
        ai_docs_ctrl_back($back, 'You do not have access to that document.', 'error');
    }
    return $doc;
}

/** Numeric quota limit when the core returns one (int or array), else null. */
function ai_docs_ctrl_quota_limit(mixed $quota): ?int
{
    if (is_int($quota) || (is_string($quota) && is_numeric($quota))) {
        return (int) $quota;
    }
    if (is_array($quota)) {
        foreach (['limit', 'max', 'quota', 'total', 'allowed'] as $key) {
            if (isset($quota[$key]) && is_numeric($quota[$key])) {
                return (int) $quota[$key];
            }
        }
    }
    return null;
}

function ai_docs_ctrl_rate_limit(string $back, int $uid, string $action): void
{
    if (function_exists('rate_limit')
        && rate_limit('ai-docs-' . $action . ':' . $uid, 60, 3600) === false) {
        ai_docs_ctrl_back($back, 'Too many document changes in a short time. Please wait a bit.', 'error');
    }
}

/* ------------------------------------------------------------- user pages */

/** GET /ai-docs — own + global + project docs, search, quota, add forms. */
function page_ai_docs(): void
{
    $user = require_login();
    ai_docs_ctrl_ensure_schema();
    $uid = (int) $user['id'];

    $search = mb_substr(ai_docs_ctrl_input('q', ai_docs_ctrl_input('search')), 0, 200);

    $docs = [];
    if (function_exists('ai_docs_list_for_user')) {
        try {
            $listed = ai_docs_list_for_user($uid, $search);
            $docs = is_array($listed) ? $listed : [];
        } catch (Throwable) {
            $docs = [];
        }
    }

    $quota = null;
    if (function_exists('ai_docs_user_quota')) {
        try {
            $quota = ai_docs_user_quota($uid);
        } catch (Throwable) {
            $quota = null;
        }
    }
    $used = 0;
    if (function_exists('ai_docs_count_user')) {
        try {
            $used = (int) ai_docs_count_user($uid);
        } catch (Throwable) {
            $used = 0;
        }
    }

    view('pages/ai-docs', seo(
        'AI Docs — Its2Pawan AI Builder',
        'Upload, paste or import documents and the AI builder will use them '
        . 'as knowledge for your projects.'
    ) + [
        'user'             => $user,
        'docs'             => $docs,
        'search'           => $search,
        'q'                => $search,
        // View expects an int doc-count quota; normalise array returns too.
        'quota'            => ai_docs_ctrl_quota_limit($quota) ?? 0,
        'quota_limit'      => ai_docs_ctrl_quota_limit($quota),
        'used'             => $used,
        'projects'         => ai_docs_user_projects($uid),
        'max_mb'           => ai_docs_ctrl_max_mb(),
        'extensions'       => ai_docs_ctrl_extensions(),
        'is_admin_section' => false,
        'is_admin'         => is_admin(),
        'breadcrumbs'      => [
            ['label' => 'Dashboard', 'url' => '/dashboard'],
            ['label' => 'AI Docs', 'url' => '/ai-docs'],
        ],
    ]);
}

/* ------------------------------------------------------------ create flow */

/**
 * Shared upload/paste/import-url handler for user and admin sections.
 * $kind: upload|paste|url. Admin docs are forced scope=global,
 * source_type=admin and skip the per-user quota.
 */
function ai_docs_ctrl_create(string $kind, bool $adminSection): void
{
    $user = $adminSection ? require_admin() : require_login();
    $back = $adminSection ? '/admin/ai-docs' : '/ai-docs';
    ai_docs_ctrl_require_post($back);
    ai_docs_ctrl_require_core($back);
    $uid = (int) $user['id'];
    ai_docs_ctrl_rate_limit($back, $uid, $kind);

    $title = ai_docs_ctrl_input('title');
    $tags = ai_docs_ctrl_input('tags');
    if (mb_strlen($title) > 200) {
        ai_docs_ctrl_back($back, 'Title is too long (max 200 characters).', 'error');
    }
    if (mb_strlen($tags) > 500) {
        ai_docs_ctrl_back($back, 'Tags are too long (max 500 characters).', 'error');
    }

    $scope = ai_docs_ctrl_scope($adminSection);
    if ($scope === null) {
        ai_docs_ctrl_back($back, 'Only admins can add global documents (Admin → AI Docs).', 'error');
    }

    $projectId = null;
    if (!$adminSection && $scope === 'project') {
        $projectId = (int) ai_docs_ctrl_input('project_id', '0');
        if ($projectId <= 0) {
            ai_docs_ctrl_back($back, 'Choose which project this document belongs to.', 'error');
        }
        // Friendly pre-check; the core validates ownership again on create.
        $ownIds = array_column(ai_docs_user_projects($uid), 'id');
        if (!in_array($projectId, $ownIds, true)) {
            ai_docs_ctrl_back($back, 'That project was not found on your account.', 'error');
        }
    }

    // Quota pre-check (count-based quotas only; core enforces the real one).
    if (!$adminSection && function_exists('ai_docs_user_quota') && function_exists('ai_docs_count_user')) {
        try {
            $limit = ai_docs_ctrl_quota_limit(ai_docs_user_quota($uid));
            if ($limit !== null && $limit > 0 && (int) ai_docs_count_user($uid) >= $limit) {
                ai_docs_ctrl_back(
                    $back,
                    'Document quota reached (' . $limit . '). Delete a document or upgrade your plan to add more.',
                    'error'
                );
            }
        } catch (Throwable) {
            // Let the core decide on create.
        }
    }

    // Upload honours the enabled checkbox literally (absent = unchecked);
    // paste/url forms may not send the field, so they default to enabled.
    $enabled = ai_docs_ctrl_enabled(!isset($_POST['enabled_present']));

    $content = '';
    $sourceUrl = null;
    $originalName = null;
    $ext = 'md';
    $mime = 'text/markdown';

    if ($kind === 'upload') {
        [$content, $title, $originalName, $ext, $mime] =
            ai_docs_ctrl_read_upload($back, $title);
    } elseif ($kind === 'paste') {
        $content = (string) ($_POST['content'] ?? '');
        if (strlen($content) > 2 * 1024 * 1024) {
            ai_docs_ctrl_back($back, 'Pasted content is too large (max 2 MB). Upload it as a file instead.', 'error');
        }
        if (trim($content) === '') {
            ai_docs_ctrl_back($back, 'Paste some document content first.', 'error');
        }
        if ($title === '') {
            $title = 'Untitled document';
        }
    } else { // url
        $url = ai_docs_ctrl_input('url');
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false
            || !in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) {
            ai_docs_ctrl_back($back, 'Enter a valid http(s) URL to import.', 'error');
        }
        if (!function_exists('ai_docs_fetch_url')) {
            ai_docs_ctrl_back($back, 'URL import is not available yet.', 'error');
        }
        try {
            $fetched = ai_docs_fetch_url($url);
        } catch (Throwable $ex) {
            ai_docs_ctrl_back($back, 'Could not import that URL: ' . $ex->getMessage(), 'error');
        }
        $result = ai_docs_ctrl_result($fetched, 'Could not import that URL.');
        $content = is_array($fetched) ? (string) ($fetched['text'] ?? $fetched['content'] ?? '') : '';
        if (!$result['ok'] || trim($content) === '') {
            ai_docs_ctrl_back(
                $back,
                $result['ok'] ? 'No readable text was found at that URL.' : $result['error'],
                'error'
            );
        }
        if ($title === '') {
            $title = trim((string) (is_array($fetched) ? ($fetched['title'] ?? '') : ''));
            if ($title === '') {
                $title = (string) (parse_url($url, PHP_URL_HOST) ?: 'Imported document');
            }
            $title = mb_substr($title, 0, 200);
        }
        $sourceUrl = $url;
        $ext = 'txt';
        $mime = 'text/plain';
    }

    $data = [
        'title'         => $title,
        'tags'          => $tags,
        'scope'         => $scope,
        'project_id'    => $projectId,
        'enabled'       => $enabled ? 1 : 0,
        'source_type'   => $adminSection ? 'admin' : $kind,
        'source_url'    => $sourceUrl,
        'original_name' => $originalName,
        'ext'           => $ext,
        'mime'          => $mime,
        'is_admin_global' => $adminSection,
    ];

    try {
        $created = ai_docs_create($uid, $data, $content);
    } catch (Throwable $ex) {
        ai_docs_ctrl_back($back, $ex->getMessage(), 'error');
    }
    $result = ai_docs_ctrl_result($created, 'Could not save that document.');
    if (!$result['ok']) {
        ai_docs_ctrl_back($back, $result['error'], 'error');
    }

    // Index straight away so the builder can use the doc immediately
    // (index_doc is expected to be idempotent — the reindex route relies
    // on the same property).
    $chunks = 0;
    $indexError = '';
    if ($result['id'] > 0 && function_exists('ai_docs_index_doc')) {
        try {
            $indexed = ai_docs_ctrl_result(ai_docs_index_doc($result['id']), 'Indexing failed.');
            $chunks = $indexed['chunks'];
            if (!$indexed['ok']) {
                $indexError = $indexed['error'];
            }
        } catch (Throwable $ex) {
            $indexError = $ex->getMessage();
        }
    }

    flash(
        'Document "' . $title . '" saved'
        . ($adminSection ? ' as a global document for all users' : '')
        . ($chunks > 0 ? ' and indexed (' . $chunks . ' chunks)' : '')
        . ($enabled ? '.' : ' (disabled — enable it when you want the AI to use it).'),
        'success'
    );
    if ($indexError !== '') {
        flash('Saved, but indexing failed: ' . $indexError . ' Use Reindex to retry.', 'error');
    }
    redirect($back);
}

/**
 * Validate + read $_FILES['doc'] and extract its text via the core.
 * Returns [content, title, originalName, ext, mime]; redirects on error.
 */
function ai_docs_ctrl_read_upload(string $back, string $title): array
{
    $file = $_FILES['doc'] ?? null;
    if (!is_array($file) || !isset($file['tmp_name']) || !is_string($file['tmp_name'])
        || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        ai_docs_ctrl_back($back, 'Choose a document file to upload.', 'error');
    }
    $uploadError = (int) ($file['error'] ?? UPLOAD_ERR_OK);
    if ($uploadError !== UPLOAD_ERR_OK) {
        $message = match ($uploadError) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE =>
                'That file is too large (max ' . ai_docs_ctrl_max_mb() . ' MB).',
            UPLOAD_ERR_PARTIAL => 'The upload was interrupted — please try again.',
            default => 'The upload failed — please try again.',
        };
        ai_docs_ctrl_back($back, $message, 'error');
    }

    $tmpName = (string) $file['tmp_name'];
    // Real uploads only; plain files are accepted under CLI for testing.
    $readable = is_uploaded_file($tmpName)
        || (PHP_SAPI === 'cli' && is_file($tmpName));
    if (!$readable) {
        ai_docs_ctrl_back($back, 'The uploaded file could not be read — please try again.', 'error');
    }
    $size = (int) (filesize($tmpName) ?: 0);
    if ($size <= 0) {
        ai_docs_ctrl_back($back, 'That file is empty.', 'error');
    }
    if ($size > ai_docs_ctrl_max_bytes()) {
        ai_docs_ctrl_back($back, 'That file is too large (max ' . ai_docs_ctrl_max_mb() . ' MB).', 'error');
    }

    $originalName = basename((string) ($file['name'] ?? 'document'));
    $ext = '';
    $mime = '';

    if (function_exists('ai_docs_validate_upload')) {
        try {
            $validated = ai_docs_validate_upload($file);
        } catch (Throwable $ex) {
            ai_docs_ctrl_back($back, $ex->getMessage(), 'error');
        }
        $result = ai_docs_ctrl_result($validated, 'That file type is not allowed.');
        if (!$result['ok']) {
            ai_docs_ctrl_back($back, $result['error'], 'error');
        }
        if (is_array($validated)) {
            $ext = ltrim(strtolower((string) ($validated['ext'] ?? '')), '.');
            $mime = (string) ($validated['mime'] ?? $validated['mime_type'] ?? '');
        }
    }
    if ($ext === '') {
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (!in_array($ext, ai_docs_ctrl_extensions(), true)) {
            ai_docs_ctrl_back(
                $back,
                'That file type is not allowed. Allowed: '
                . implode(', ', array_map(static fn (string $e): string => '.' . $e, ai_docs_ctrl_extensions()))
                . '.',
                'error'
            );
        }
    }
    if ($mime === '') {
        $mime = (string) (function_exists('mime_content_type')
            ? (mime_content_type($tmpName) ?: '')
            : ($file['type'] ?? ''));
    }

    $bytes = file_get_contents($tmpName);
    if ($bytes === false || $bytes === '') {
        ai_docs_ctrl_back($back, 'The uploaded file could not be read — please try again.', 'error');
    }

    if (function_exists('ai_docs_extract_text')) {
        try {
            $extracted = ai_docs_extract_text($bytes, $ext);
        } catch (Throwable $ex) {
            ai_docs_ctrl_back($back, $ex->getMessage(), 'error');
        }
        $result = ai_docs_ctrl_result($extracted, 'Could not read text from that file.');
        $content = is_array($extracted) ? (string) ($extracted['text'] ?? $extracted['content'] ?? '') : '';
        if (!$result['ok'] || trim($content) === '') {
            ai_docs_ctrl_back(
                $back,
                $result['ok'] ? 'No readable text was found in that file.' : $result['error'],
                'error'
            );
        }
    } elseif (in_array($ext, ['txt', 'md', 'csv', 'json'], true)) {
        $content = $bytes;
    } elseif (in_array($ext, ['html', 'htm'], true)) {
        $content = trim(html_entity_decode(strip_tags($bytes), ENT_QUOTES, 'UTF-8'));
    } else {
        ai_docs_ctrl_back($back, 'Text extraction for .' . $ext . ' files is not available yet.', 'error');
    }

    if ($title === '') {
        $title = mb_substr(pathinfo($originalName, PATHINFO_FILENAME) ?: 'Untitled document', 0, 200);
    }

    return [$content, $title, $originalName, $ext, $mime];
}

/** POST /ai-docs/upload — fields: doc (file), title?, tags?, scope, project_id?, enabled? */
function ai_docs_upload(): void
{
    ai_docs_ctrl_create('upload', false);
}

/** POST /ai-docs/paste — fields: title, tags?, scope, project_id?, content (max 2 MB), enabled? */
function ai_docs_paste(): void
{
    ai_docs_ctrl_create('paste', false);
}

/** POST /ai-docs/import-url — fields: url, title?, tags?, scope, project_id?, enabled? */
function ai_docs_import_url(): void
{
    ai_docs_ctrl_create('url', false);
}

/* ---------------------------------------------------------------- preview */

/**
 * Resolve the stored file for a doc. Uses the core ai_docs_safe_path()
 * when it exists (argument shape adapted via reflection); otherwise the
 * stored_path is realpath-checked to stay inside the app/storage roots.
 */
function ai_docs_ctrl_stored_file(array $doc, int $uid): ?string
{
    $storedPath = trim((string) ($doc['stored_path'] ?? $doc['path'] ?? $doc['file_path'] ?? ''));

    if (function_exists('ai_docs_safe_path')) {
        try {
            $args = [];
            foreach ((new ReflectionFunction('ai_docs_safe_path'))->getParameters() as $param) {
                $name = strtolower($param->getName());
                $type = $param->getType();
                $typeName = $type instanceof ReflectionNamedType ? $type->getName() : '';
                $args[] = match (true) {
                    in_array($name, ['doc', 'document', 'row'], true) || $typeName === 'array' => $doc,
                    in_array($name, ['uid', 'user_id', 'owner_id'], true) => $uid,
                    in_array($name, ['id', 'doc_id', 'document_id'], true) || $typeName === 'int'
                        => (int) ($doc['id'] ?? 0),
                    default => $storedPath,
                };
            }
            $resolved = ai_docs_safe_path(...$args);
            if (is_string($resolved) && $resolved !== '' && is_file($resolved)) {
                return $resolved;
            }
            if (is_array($resolved)) {
                foreach (['path', 'stored_path', 'file'] as $key) {
                    if (!empty($resolved[$key]) && is_file((string) $resolved[$key])) {
                        return (string) $resolved[$key];
                    }
                }
            }
        } catch (Throwable) {
            // Fall through to the manual guard below.
        }
    }

    if ($storedPath === '' || str_contains($storedPath, "\0")) {
        return null;
    }
    $roots = array_filter([
        defined('STORAGE_PATH') ? (string) STORAGE_PATH : null,
        defined('BASE_PATH') ? (string) BASE_PATH : null,
        dirname(__DIR__),
    ]);
    $candidates = [];
    if (str_starts_with($storedPath, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $storedPath)) {
        $candidates[] = $storedPath;
    } else {
        foreach ($roots as $root) {
            $candidates[] = rtrim($root, '/') . '/' . ltrim($storedPath, '/');
        }
        // Bare filename stored under the conventional docs folder.
        foreach ($roots as $root) {
            $candidates[] = rtrim($root, '/') . '/ai-docs/' . basename($storedPath);
            $candidates[] = rtrim($root, '/') . '/storage/ai-docs/' . basename($storedPath);
        }
    }
    $realRoots = [];
    foreach ($roots as $root) {
        $real = realpath($root);
        if ($real !== false) {
            $realRoots[] = rtrim(str_replace('\\', '/', $real), '/') . '/';
        }
    }
    foreach ($candidates as $candidate) {
        $real = realpath($candidate);
        if ($real === false || !is_file($real)) {
            continue;
        }
        $normalised = str_replace('\\', '/', $real);
        foreach ($realRoots as $root) {
            if (str_starts_with($normalised, $root)) {
                return $real;
            }
        }
    }
    return null;
}

function ai_docs_ctrl_chunks_count(array $doc): int
{
    foreach (['chunk_count', 'chunks_count', 'chunks'] as $key) {
        if (isset($doc[$key]) && is_numeric($doc[$key])) {
            return (int) $doc[$key];
        }
    }
    $id = (int) ($doc['id'] ?? 0);
    if ($id <= 0) {
        return 0;
    }
    foreach (['ai_doc_chunks', 'ai_docs_chunks', 'document_chunks'] as $table) {
        foreach (['doc_id', 'document_id', 'ai_doc_id'] as $column) {
            try {
                $stmt = db()->prepare("SELECT COUNT(*) FROM {$table} WHERE {$column} = ?");
                $stmt->execute([$id]);
                return (int) $stmt->fetchColumn();
            } catch (Throwable) {
                continue;
            }
        }
    }
    return 0;
}

/** GET /ai-docs/{id} — preview (access-checked), optional ?q= search term. */
function ai_docs_preview(int $id): void
{
    $user = require_login();
    ai_docs_ctrl_ensure_schema();
    $uid = (int) $user['id'];

    $doc = ai_docs_ctrl_get_doc($id);
    if ($doc === null) {
        ai_docs_ctrl_back('/ai-docs', 'That document was not found.', 'error');
    }
    if (!ai_docs_ctrl_can_access($doc, $uid)) {
        ai_docs_ctrl_back('/ai-docs', 'You do not have access to that document.', 'error');
    }

    $search = mb_substr(ai_docs_ctrl_input('q', ai_docs_ctrl_input('search')), 0, 200);

    $content = '';
    $truncated = false;
    $file = ai_docs_ctrl_stored_file($doc, $uid);
    if ($file !== null) {
        $cap = 4 * 1024 * 1024;
        $size = (int) (filesize($file) ?: 0);
        $read = $size > $cap
            ? file_get_contents($file, false, null, 0, $cap)
            : file_get_contents($file);
        if ($read !== false) {
            $content = $read;
            $truncated = $size > $cap;
        }
    }
    if ($content === '') {
        // Fall back to any text column the core row carries.
        foreach (['content', 'content_text', 'extracted_text', 'text', 'body'] as $key) {
            if (!empty($doc[$key]) && is_string($doc[$key])) {
                $content = $doc[$key];
                break;
            }
        }
    }
    if ($content === '') {
        flash('The stored file for this document could not be read.', 'error');
    }
    if ($truncated) {
        $content .= "\n\n[Preview truncated — the full document is larger.]";
    }

    // markdown.php escapes before rendering; never echo raw doc HTML.
    $renderedHtml = function_exists('markdown_to_html')
        ? markdown_to_html($content)
        : nl2br(e($content));

    $isGlobal = ai_docs_ctrl_doc_scope($doc) === 'global';
    view('pages/ai-docs-preview', seo(
        (string) ($doc['title'] ?? 'Document') . ' — AI Docs — Its2Pawan AI Builder',
        'Preview of an AI knowledge document.'
    ) + [
        'user'             => $user,
        'doc'              => $doc,
        'content'          => $content,
        'rendered_html'    => $renderedHtml,
        'chunks_count'     => ai_docs_ctrl_chunks_count($doc),
        'search'           => $search,
        'q'                => $search,
        'truncated'        => $truncated,
        'is_admin_section' => $isGlobal && is_admin(),
        'is_admin'         => is_admin(),
        'back_url'         => $isGlobal && is_admin() ? '/admin/ai-docs' : '/ai-docs',
        'breadcrumbs'      => [
            ['label' => 'Dashboard', 'url' => '/dashboard'],
            ['label' => 'AI Docs', 'url' => '/ai-docs'],
            ['label' => (string) ($doc['title'] ?? 'Document')],
        ],
    ]);
}

/* ------------------------------------------------------ toggle/delete/etc */

/** Shared toggle handler; explicit enabled field wins, otherwise flips. */
function ai_docs_ctrl_toggle(int $id, bool $adminSection): void
{
    $user = $adminSection ? require_admin() : require_login();
    $back = $adminSection ? '/admin/ai-docs' : '/ai-docs';
    ai_docs_ctrl_require_post($back);
    ai_docs_ctrl_ensure_schema();

    $doc = ai_docs_ctrl_doc_or_redirect($id, $user, $adminSection);
    $enabled = isset($_POST['enabled'])
        ? ai_docs_ctrl_enabled(true)
        : !ai_docs_ctrl_doc_enabled($doc);

    if (!function_exists('ai_docs_set_enabled')) {
        ai_docs_ctrl_back($back, 'AI Docs are not available yet.', 'error');
    }
    try {
        $result = ai_docs_ctrl_result(
            ai_docs_set_enabled($id, $enabled),
            'Could not update that document.'
        );
    } catch (Throwable $ex) {
        ai_docs_ctrl_back($back, $ex->getMessage(), 'error');
    }
    if (!$result['ok']) {
        ai_docs_ctrl_back($back, $result['error'], 'error');
    }
    ai_docs_ctrl_back(
        $back,
        'Document "' . (string) ($doc['title'] ?? 'Untitled') . '" is now '
        . ($enabled ? 'enabled — the AI can use it.' : 'disabled — the AI will skip it.'),
        'success'
    );
}

/** POST /ai-docs/{id}/toggle */
function ai_docs_toggle(int $id): void
{
    ai_docs_ctrl_toggle($id, false);
}

/** POST /admin/ai-docs/{id}/toggle */
function admin_ai_docs_toggle(int $id): void
{
    ai_docs_ctrl_toggle($id, true);
}

/** Shared delete handler (core deletion via ai_docs_delete when present). */
function ai_docs_ctrl_delete(int $id, bool $adminSection): void
{
    $user = $adminSection ? require_admin() : require_login();
    $back = $adminSection ? '/admin/ai-docs' : '/ai-docs';
    ai_docs_ctrl_require_post($back);
    ai_docs_ctrl_ensure_schema();

    $doc = ai_docs_ctrl_doc_or_redirect($id, $user, $adminSection);

    try {
        if (!empty($GLOBALS['AI_DOCS_CORE_DELETE'])) {
            $deleted = ai_docs_delete($id); // core library function
        } elseif (function_exists('ai_docs_remove')) {
            $deleted = ai_docs_remove($id);
        } elseif (function_exists('ai_docs_destroy')) {
            $deleted = ai_docs_destroy($id);
        } elseif (function_exists('ai_docs_delete_doc')) {
            $deleted = ai_docs_delete_doc($id);
        } else {
            ai_docs_ctrl_back($back, 'AI Docs are not available yet.', 'error');
        }
        $result = ai_docs_ctrl_result($deleted, 'Could not delete that document.');
    } catch (Throwable $ex) {
        ai_docs_ctrl_back($back, $ex->getMessage(), 'error');
    }
    if (!$result['ok']) {
        ai_docs_ctrl_back($back, $result['error'], 'error');
    }
    ai_docs_ctrl_back(
        $back,
        'Document "' . (string) ($doc['title'] ?? 'Untitled') . '" deleted.',
        'success'
    );
}

/**
 * POST /ai-docs/{id}/delete — wire the route to THIS name, not
 * ai_docs_delete() (that is the core deletion function; see file header).
 */
function ai_docs_delete_handler(int $id): void
{
    ai_docs_ctrl_delete($id, false);
}

/** Alias matching the router's fallback naming convention. */
function ai_docs_delete_handle(int $id): void
{
    ai_docs_ctrl_delete($id, false);
}

/** POST /admin/ai-docs/{id}/delete */
function admin_ai_docs_delete(int $id): void
{
    ai_docs_ctrl_delete($id, true);
}

/** Shared reindex handler. */
function ai_docs_ctrl_reindex(int $id, bool $adminSection): void
{
    $user = $adminSection ? require_admin() : require_login();
    $back = $adminSection ? '/admin/ai-docs' : '/ai-docs';
    ai_docs_ctrl_require_post($back);
    ai_docs_ctrl_ensure_schema();

    $doc = ai_docs_ctrl_doc_or_redirect($id, $user, $adminSection);

    if (!function_exists('ai_docs_index_doc')) {
        ai_docs_ctrl_back($back, 'Indexing is not available yet.', 'error');
    }
    try {
        $result = ai_docs_ctrl_result(
            ai_docs_index_doc($id),
            'Reindexing failed.'
        );
    } catch (Throwable $ex) {
        ai_docs_ctrl_back($back, $ex->getMessage(), 'error');
    }
    if (!$result['ok']) {
        ai_docs_ctrl_back($back, $result['error'], 'error');
    }
    ai_docs_ctrl_back(
        $back,
        'Document "' . (string) ($doc['title'] ?? 'Untitled') . '" reindexed'
        . ($result['chunks'] > 0 ? ' (' . $result['chunks'] . ' chunks)' : '') . '.',
        'success'
    );
}

/** POST /ai-docs/{id}/reindex */
function ai_docs_reindex(int $id): void
{
    ai_docs_ctrl_reindex($id, false);
}

/** POST /admin/ai-docs/{id}/reindex */
function admin_ai_docs_reindex(int $id): void
{
    ai_docs_ctrl_reindex($id, true);
}

/* ------------------------------------------------------------ admin pages */

/** GET /admin/ai-docs — global documents only, plus the total doc count. */
function admin_ai_docs(): void
{
    $user = require_admin();
    ai_docs_ctrl_ensure_schema();
    $uid = (int) $user['id'];

    $search = mb_substr(ai_docs_ctrl_input('q', ai_docs_ctrl_input('search')), 0, 200);

    $docs = [];
    if (function_exists('ai_docs_list_for_user')) {
        try {
            $listed = ai_docs_list_for_user($uid, $search);
            if (is_array($listed)) {
                $docs = array_values(array_filter(
                    $listed,
                    static fn ($doc): bool => is_array($doc)
                        && ai_docs_ctrl_doc_scope($doc) === 'global'
                ));
            }
        } catch (Throwable) {
            $docs = [];
        }
    }

    $allDocsCount = null;
    foreach (['ai_docs', 'ai_documents', 'documents'] as $table) {
        try {
            $allDocsCount = (int) db()->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
            break;
        } catch (Throwable) {
            continue;
        }
    }
    if ($allDocsCount === null) {
        $allDocsCount = count($docs);
    }

    view('pages/admin/ai-docs', seo(
        'Admin — AI Docs — Its2Pawan AI Builder',
        'Global knowledge documents available to every user\'s AI builder.'
    ) + [
        'user'             => $user,
        'docs'             => $docs,
        'all_docs_count'   => $allDocsCount,
        'global_count'     => count($docs),
        'search'           => $search,
        'q'                => $search,
        'projects'         => ai_docs_user_projects($uid),
        'max_mb'           => ai_docs_ctrl_max_mb(),
        'extensions'       => ai_docs_ctrl_extensions(),
        'is_admin_section' => true,
        'is_admin'         => true,
        'breadcrumbs'      => [
            ['label' => 'Admin', 'url' => '/admin'],
            ['label' => 'AI Docs', 'url' => '/admin/ai-docs'],
        ],
    ]);
}

/** POST /admin/ai-docs/upload — global doc, source_type=admin, no quota. */
function admin_ai_docs_upload(): void
{
    ai_docs_ctrl_create('upload', true);
}

/** POST /admin/ai-docs/paste — global doc, source_type=admin, no quota. */
function admin_ai_docs_paste(): void
{
    ai_docs_ctrl_create('paste', true);
}

/** POST /admin/ai-docs/import-url — global doc, source_type=admin, no quota. */
function admin_ai_docs_import_url(): void
{
    ai_docs_ctrl_create('url', true);
}

/* ------------------------------------------- conditional handler alias */

// Only when the core library does NOT define ai_docs_delete() (e.g. it was
// renamed) may the route handler claim that name. When the core defines
// it — the expected setup — this block is skipped and the route must use
// ai_docs_delete_handler() (see file header).
if (empty($GLOBALS['AI_DOCS_CORE_DELETE']) && !function_exists('ai_docs_delete')) {
    function ai_docs_delete(int $id): void
    {
        ai_docs_ctrl_delete($id, false);
    }
}
