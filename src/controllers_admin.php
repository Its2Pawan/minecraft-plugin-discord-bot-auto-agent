<?php
/**
 * Admin controllers: stats dashboard, user credit management, projects,
 * contact messages and plan editing.
 *
 * Contract helpers (provided by core): e(), csrf_field(), csrf_check(),
 * flash(msg,type), redirect(), current_user(), require_login(),
 * require_admin(), view(name,data), db(), env(),
 * add_credits(uid,amt,reason), rate_limit(key,max,window).
 */

/* ---------------------------------------------------------------- helpers */

function admin_is_post(): bool
{
    return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function admin_input(string $key, string $default = ''): string
{
    $value = $_POST[$key] ?? $_GET[$key] ?? $default;
    return is_string($value) ? trim($value) : $default;
}

/** csrf_check() may die/redirect itself, or return false — handle both. */
function admin_csrf_or_back(string $back): bool
{
    if (csrf_check() === false) {
        flash('Your session expired. Please try again.', 'error');
        redirect($back);
        return false;
    }
    return true;
}

function admin_count(string $sql, array $params = []): int
{
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return (int) $stmt->fetchColumn();
}

/* --------------------------------------------------------------- dashboard */

function admin_dashboard()
{
    require_admin();

    $usersCount    = admin_count('SELECT COUNT(*) FROM users');
    $adminsCount   = admin_count("SELECT COUNT(*) FROM users WHERE role = 'admin'");
    $projectsCount = admin_count('SELECT COUNT(*) FROM projects');
    $messagesCount = admin_count('SELECT COUNT(*) FROM contact_messages');
    $creditsHeld   = admin_count('SELECT COALESCE(SUM(credits), 0) FROM users');
    $creditsIssued = admin_count('SELECT COALESCE(SUM(amount), 0) FROM credit_transactions WHERE amount > 0');
    $plansCount    = admin_count('SELECT COUNT(*) FROM plans');

    $recentUsers = db()->query(
        'SELECT id, email, username, role, credits, created_at FROM users ORDER BY id DESC LIMIT 5'
    )->fetchAll(PDO::FETCH_ASSOC);

    $recentProjects = db()->query(
        'SELECT p.id, p.name, p.type, p.mode, p.status, p.created_at, u.username, u.email
         FROM projects p LEFT JOIN users u ON u.id = p.user_id
         ORDER BY p.id DESC LIMIT 5'
    )->fetchAll(PDO::FETCH_ASSOC);

    $recentMessages = db()->query(
        'SELECT * FROM contact_messages ORDER BY id DESC LIMIT 5'
    )->fetchAll(PDO::FETCH_ASSOC);

    $stats = [
        'users'          => $usersCount,
        'admins'         => $adminsCount,
        'projects'       => $projectsCount,
        'messages'       => $messagesCount,
        'credits_held'   => $creditsHeld,
        'credits_issued' => $creditsIssued,
        'plans'          => $plansCount,
    ];

    return view('pages/admin/dashboard', [
        'title' => 'Admin dashboard — Its2Pawan AI Builder',
        'stats'           => $stats,
        'usersCount'      => $usersCount,
        'projectsCount'   => $projectsCount,
        'messagesCount'   => $messagesCount,
        'creditsHeld'     => $creditsHeld,
        'creditsIssued'   => $creditsIssued,
        'recentUsers'     => $recentUsers,
        'recentProjects'  => $recentProjects,
        'recentMessages'  => $recentMessages,
        'revenueNote'     => 'Online payments are not wired up yet, so revenue is not tracked in the database. '
            . 'Plan prices are managed under Admin > Plans; credits are granted manually from Admin > Users.',
    ]);
}

/* ------------------------------------------------------------------- users */

function admin_users()
{
    require_admin();

    $search = admin_input('q');
    if ($search !== '') {
        $like = '%' . $search . '%';
        $stmt = db()->prepare(
            'SELECT u.id, u.email, u.username, u.role, u.credits, u.created_at,
                    (SELECT COUNT(*) FROM projects p WHERE p.user_id = u.id) AS project_count
             FROM users u
             WHERE u.email LIKE ? OR u.username LIKE ?
             ORDER BY u.id DESC LIMIT 200'
        );
        $stmt->execute([$like, $like]);
    } else {
        $stmt = db()->prepare(
            'SELECT u.id, u.email, u.username, u.role, u.credits, u.created_at,
                    (SELECT COUNT(*) FROM projects p WHERE p.user_id = u.id) AS project_count
             FROM users u ORDER BY u.id DESC LIMIT 200'
        );
        $stmt->execute();
    }
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return view('pages/admin/users', [
        'title' => 'Admin users — Its2Pawan AI Builder',
        'users'  => $users,
        'search' => $search,
    ]);
}

/** POST /admin/credits — add to, or set, a user's credit balance. */
function admin_credits()
{
    require_admin();

    if (!admin_is_post()) {
        redirect('/admin/users');
        return null;
    }
    if (!admin_csrf_or_back('/admin/users')) {
        return null;
    }

    $userId = (int) admin_input('user_id', '0');
    $amountRaw = admin_input('amount', '');
    $mode = admin_input('mode', 'add');
    if (!in_array($mode, ['add', 'set'], true)) {
        $mode = 'add';
    }
    $reason = admin_input('reason');

    if ($userId <= 0 || $amountRaw === '' || !is_numeric($amountRaw)) {
        flash('Please choose a user and enter a valid credit amount.', 'error');
        redirect('/admin/users');
        return null;
    }
    $amount = (int) $amountRaw;

    $stmt = db()->prepare('SELECT id, username, credits FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        flash('User not found.', 'error');
        redirect('/admin/users');
        return null;
    }

    if ($mode === 'set') {
        if ($amount < 0) {
            flash('Balance cannot be set below zero.', 'error');
            redirect('/admin/users');
            return null;
        }
        $delta = $amount - (int) $user['credits'];
        $label = $reason !== '' ? $reason : 'Admin set balance to ' . $amount . ' credits';
    } else {
        $delta = $amount;
        $label = $reason !== '' ? $reason : 'Admin credit adjustment';
    }

    if ($delta === 0) {
        flash('No change: ' . $user['username'] . ' already has ' . (int) $user['credits'] . ' credits.', 'success');
        redirect('/admin/users');
        return null;
    }

    add_credits($userId, $delta, $label);

    $stmt = db()->prepare('SELECT credits FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $newBalance = (int) $stmt->fetchColumn();

    flash(
        ($delta > 0 ? 'Added ' : 'Removed ') . abs($delta) . ' credits '
        . ($delta > 0 ? 'to ' : 'from ') . $user['username']
        . '. New balance: ' . $newBalance . ' credits.',
        'success'
    );
    redirect('/admin/users');
    return null;
}

/* ---------------------------------------------------------------- projects */

function admin_projects()
{
    require_admin();

    $search = admin_input('q');
    $status = admin_input('status');

    $where  = [];
    $params = [];
    if ($search !== '') {
        $where[]  = '(p.name LIKE ? OR u.email LIKE ? OR u.username LIKE ?)';
        $like     = '%' . $search . '%';
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }
    if ($status !== '') {
        $where[]  = 'p.status = ?';
        $params[] = $status;
    }

    $sql = 'SELECT p.id, p.user_id, p.name, p.type, p.prompt, p.mode, p.status,
                   p.created_at, p.updated_at, u.username, u.email
            FROM projects p LEFT JOIN users u ON u.id = p.user_id'
        . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
        . ' ORDER BY p.id DESC LIMIT 200';

    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $projects = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return view('pages/admin/projects', [
        'title' => 'Admin projects — Its2Pawan AI Builder',
        'projects' => $projects,
        'search'   => $search,
        'status'   => $status,
    ]);
}

/* ---------------------------------------------------------------- messages */

function admin_messages()
{
    require_admin();

    $messages = db()->query(
        'SELECT * FROM contact_messages ORDER BY id DESC LIMIT 200'
    )->fetchAll(PDO::FETCH_ASSOC);

    return view('pages/admin/messages', [
        'title' => 'Admin messages — Its2Pawan AI Builder',
        'messages' => $messages,
    ]);
}

/* ------------------------------------------------------------------- plans */

function admin_plans()
{
    require_admin();

    $plans = db()->query(
        'SELECT id, slug, name, price, credits, features, sort FROM plans ORDER BY sort ASC, id ASC'
    )->fetchAll(PDO::FETCH_ASSOC);

    return view('pages/admin/plans', [
        'title' => 'Admin plans — Its2Pawan AI Builder',
        'plans' => $plans,
    ]);
}

/** POST /admin/plans — save one plan's price / credits / features. */
function admin_plans_save()
{
    require_admin();

    if (!admin_is_post()) {
        redirect('/admin/plans');
        return null;
    }
    if (!admin_csrf_or_back('/admin/plans')) {
        return null;
    }

    $planId     = (int) admin_input('id', '0');
    $name       = admin_input('name');
    $priceRaw   = admin_input('price', '');
    $creditsRaw = admin_input('credits', '');
    $features   = (string) ($_POST['features'] ?? '');
    $sortRaw    = admin_input('sort', '');

    if ($planId <= 0 || $priceRaw === '' || !is_numeric($priceRaw)
        || $creditsRaw === '' || !is_numeric($creditsRaw)) {
        flash('Please enter a valid price and credit amount for the plan.', 'error');
        redirect('/admin/plans');
        return null;
    }

    $price   = max(0, (float) $priceRaw);
    $credits = max(0, (int) $creditsRaw);
    $sort    = $sortRaw === '' ? 0 : (int) $sortRaw;

    $stmt = db()->prepare('SELECT id, name, sort FROM plans WHERE id = ? LIMIT 1');
    $stmt->execute([$planId]);
    $plan = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$plan) {
        flash('Plan not found.', 'error');
        redirect('/admin/plans');
        return null;
    }

    if ($name === '') {
        $name = (string) $plan['name'];
    }
    if ($sortRaw === '') {
        $sort = (int) $plan['sort'];
    }

    $upd = db()->prepare(
        'UPDATE plans SET name = ?, price = ?, credits = ?, features = ?, sort = ? WHERE id = ?'
    );
    $upd->execute([$name, $price, $credits, trim($features), $sort, $planId]);

    flash('Plan "' . $name . '" updated.', 'success');
    redirect('/admin/plans');
    return null;
}
