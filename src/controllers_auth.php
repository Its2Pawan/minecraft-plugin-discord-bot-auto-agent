<?php
/**
 * Auth + user-area controllers: register, login, logout, forgot/reset
 * password, dashboard, profile and credits pages.
 *
 * Contract helpers (provided by core): e(), csrf_field(), csrf_check(),
 * flash(msg,type), redirect(), current_user(), require_login(),
 * require_admin(), view(name,data), db(), env(),
 * add_credits(uid,amt,reason), rate_limit(key,max,window).
 */

/* ---------------------------------------------------------------- helpers */

function auth_is_post(): bool
{
    return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function auth_input(string $key, string $default = ''): string
{
    $value = $_POST[$key] ?? $_GET[$key] ?? $default;
    return is_string($value) ? trim($value) : $default;
}

/** Normalise current_user() (array|object|null) to an array or null. */
function auth_user_array($user): ?array
{
    if (is_array($user)) {
        return $user;
    }
    if (is_object($user)) {
        return get_object_vars($user);
    }
    return null;
}

/** Fresh user row straight from the DB (credits/role may have changed). */
function auth_fresh_user(int $id): ?array
{
    $stmt = db()->prepare('SELECT id, email, username, role, credits, created_at FROM users WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** Start an authenticated session for $userId. */
function auth_login_session(int $userId): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    session_regenerate_id(true);
    $_SESSION['user_id'] = $userId;
}

/** csrf_check() may die/redirect itself, or return false — handle both. */
function auth_csrf_or_back(string $back): bool
{
    if (csrf_check() === false) {
        flash('Your session expired. Please try again.', 'error');
        redirect($back);
        return false;
    }
    return true;
}

/* ---------------------------------------------------------------- register */

function auth_register()
{
    // Registration can be closed from admin Site Settings
    // (registration_enabled()); login is unaffected. Both GET and POST
    // are blocked so no account can be created while it is off.
    $registrationOpen = function_exists('resolved_registration_enabled')
        ? resolved_registration_enabled()
        : (function_exists('registration_enabled') ? (bool) registration_enabled() : true);
    if (!$registrationOpen) {
        $support = '';
        if (function_exists('site_setting')) {
            try {
                $support = trim((string) (site_setting('support_email', '') ?? ''));
            } catch (Throwable) {
                $support = '';
            }
        }
        if ($support === '') {
            $support = (string) env('SUPPORT_EMAIL', 'support@rozhost.in');
        }
        $message = 'Registration is currently closed. New accounts are by admin invite only'
            . ' — please contact the admin at ' . $support . ' for an invite.'
            . ' If you already have an account, log in below.';
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            @session_start(); // so the flash below actually renders
        }
        flash($message, 'error');
        return view('pages/auth/login', [
            'title' => 'Log in — ' . (function_exists('resolved_site_name')
                ? resolved_site_name() : 'Minecraft Plugin + Discord Bot Dev Auto Agent'),
            'old' => ['email' => ''],
            'registration_closed' => true,
            'error' => $message,
        ]);
    }

    if (!auth_is_post()) {
        return view('pages/auth/register', ['title' => 'Create account — Its2Pawan AI Builder', 'old' => ['email' => '', 'username' => '']]);
    }

    if (!auth_csrf_or_back('/register')) {
        return null;
    }

    $email    = strtolower(auth_input('email'));
    $username = auth_input('username');
    $password = (string) ($_POST['password'] ?? '');
    $confirm  = (string) ($_POST['password_confirm'] ?? '');
    $old      = ['email' => $email, 'username' => $username];

    $fail = static function (string $message) use ($old) {
        flash($message, 'error');
        return view('pages/auth/register', ['title' => 'Create account — Its2Pawan AI Builder', 'old' => $old]);
    };

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return $fail('Please enter a valid email address.');
    }
    if (!preg_match('/^[A-Za-z0-9_.\-]{3,30}$/', $username)) {
        return $fail('Username must be 3-30 characters: letters, numbers, dot, dash or underscore.');
    }
    if (strlen($password) < 8) {
        return $fail('Password must be at least 8 characters long.');
    }
    if ($confirm !== '' && !hash_equals($password, $confirm)) {
        return $fail('Passwords do not match.');
    }

    $stmt = db()->prepare('SELECT id, email, username FROM users WHERE email = ? OR username = ? LIMIT 1');
    $stmt->execute([$email, $username]);
    if ($existing = $stmt->fetch(PDO::FETCH_ASSOC)) {
        return $fail(strtolower((string) $existing['email']) === $email
            ? 'An account with this email already exists. Try logging in.'
            : 'That username is already taken. Please pick another.');
    }

    $adminEmail = strtolower(trim((string) env('ADMIN_EMAIL', '')));
    $role = ($adminEmail !== '' && hash_equals($adminEmail, $email)) ? 'admin' : 'user';

    $signupRaw = env('SIGNUP_CREDITS', 100);
    $signupCredits = ($signupRaw === null || $signupRaw === '') ? 100 : max(0, (int) $signupRaw);

    $stmt = db()->prepare(
        'INSERT INTO users (email, username, password_hash, role, credits, created_at)
         VALUES (?, ?, ?, ?, 0, ?)'
    );
    $stmt->execute([
        $email,
        $username,
        password_hash($password, PASSWORD_DEFAULT),
        $role,
        date('Y-m-d H:i:s'),
    ]);
    $userId = (int) db()->lastInsertId();

    if ($signupCredits > 0) {
        try {
            add_credits($userId, $signupCredits, 'Signup bonus');
        } catch (Throwable $e) {
            $upd = db()->prepare('UPDATE users SET credits = credits + ? WHERE id = ?');
            $upd->execute([$signupCredits, $userId]);
        }
    }

    auth_login_session($userId);
    flash('Welcome aboard! ' . $signupCredits . ' free credits were added to your account.', 'success');
    redirect('/dashboard');
    return null;
}

/* ------------------------------------------------------------------- login */

function auth_login()
{
    if (!auth_is_post()) {
        return view('pages/auth/login', ['title' => 'Log in — Its2Pawan AI Builder', 'old' => ['email' => '']]);
    }

    if (!auth_csrf_or_back('/login')) {
        return null;
    }

    $identifier = auth_input('email') !== '' ? auth_input('email') : auth_input('username');
    $password   = (string) ($_POST['password'] ?? '');
    $ip         = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');

    if (rate_limit('login:' . $ip . ':' . strtolower($identifier), 5, 900) === false) {
        flash('Too many login attempts. Please wait a few minutes and try again.', 'error');
        return view('pages/auth/login', ['title' => 'Log in — Its2Pawan AI Builder', 'old' => ['email' => $identifier]]);
    }

    $stmt = db()->prepare(
        'SELECT id, email, username, password_hash, role, credits FROM users
         WHERE email = ? OR username = ? LIMIT 1'
    );
    $stmt->execute([strtolower($identifier), $identifier]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user || !password_verify($password, (string) $user['password_hash'])) {
        if (function_exists('log_login_attempt')) { log_login_attempt(false, $user ? (int)$user['id'] : null, $identifier); }
        flash('Invalid email/username or password.', 'error');
        return view('pages/auth/login', ['title' => 'Log in — Its2Pawan AI Builder', 'old' => ['email' => $identifier]]);
    }

    if (password_needs_rehash((string) $user['password_hash'], PASSWORD_DEFAULT)) {
        $upd = db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
        $upd->execute([password_hash($password, PASSWORD_DEFAULT), (int) $user['id']]);
    }

    if (function_exists('log_login_attempt')) { log_login_attempt(true, (int)$user['id'], $identifier); }
    auth_login_session((int) $user['id']);
    flash('Welcome back, ' . $user['username'] . '!', 'success');
    redirect('/dashboard');
    return null;
}

/* ------------------------------------------------------------------ logout */

function auth_logout()
{
    if (!auth_is_post()) {
        redirect('/');
        return null;
    }

    if (!auth_csrf_or_back('/dashboard')) {
        return null;
    }

    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();

    flash('You have been logged out.', 'success');
    redirect('/login');
    return null;
}

/* ---------------------------------------------------------- forgot / reset */

function auth_forgot()
{
    if (!auth_is_post()) {
        return view('pages/auth/forgot', ['title' => 'Forgot password — Its2Pawan AI Builder', 'old' => ['email' => '']]);
    }

    if (!auth_csrf_or_back('/forgot-password')) {
        return null;
    }

    $email = strtolower(auth_input('email'));
    $ip    = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    rate_limit('forgot:' . $ip . ':' . $email, 3, 3600);

    // Always the same generic message, whether the account exists or not.
    $generic = 'If an account exists for that email, a password reset link has been sent.';

    $stmt = db()->prepare('SELECT id, email, username FROM users WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($user) {
        $token     = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);
        $now       = date('Y-m-d H:i:s');
        $expires   = date('Y-m-d H:i:s', time() + 3600);

        // Invalidate any earlier unused tokens for this user.
        $upd = db()->prepare('UPDATE password_resets SET used_at = ? WHERE user_id = ? AND used_at IS NULL');
        $upd->execute([$now, (int) $user['id']]);

        $ins = db()->prepare(
            'INSERT INTO password_resets (user_id, token_hash, expires_at, used_at) VALUES (?, ?, ?, NULL)'
        );
        $ins->execute([(int) $user['id'], $tokenHash, $expires]);

        $base = rtrim((string) env('APP_URL', ''), '/');
        if ($base === '') {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $base = $scheme . '://' . (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        }
        $link = $base . '/reset-password/' . $token;

        $sent = false;
        $smtpConfigured = (string) env('SMTP_HOST', '') !== '' || (string) env('MAIL_FROM', '') !== '';
        if ($smtpConfigured) {
            $from = (string) env('MAIL_FROM', '');
            if ($from === '') {
                $from = 'no-reply@' . (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
            }
            $subject = 'Reset your password';
            $body = "Hi " . $user['username'] . ",\n\n"
                . "We received a request to reset your password. Open this link within 1 hour:\n\n"
                . $link . "\n\n"
                . "If you did not request this, you can safely ignore this email.\n";
            $headers = 'From: ' . $from . "\r\n" . 'Content-Type: text/plain; charset=UTF-8';
            $sent = @mail((string) $user['email'], $subject, $body, $headers);
        }

        if (!$sent) {
            // No working mail transport: park the link for the admin/dev.
            $logDir = dirname(__DIR__) . '/storage/logs';
            if (!is_dir($logDir)) {
                @mkdir($logDir, 0775, true);
            }
            @file_put_contents(
                $logDir . '/reset-links.log',
                '[' . $now . '] user_id=' . (int) $user['id'] . ' email=' . $user['email']
                . ' expires=' . $expires . ' link=' . $link . PHP_EOL,
                FILE_APPEND | LOCK_EX
            );
        }
    }

    flash($generic, 'success');
    redirect('/forgot-password');
    return null;
}

function auth_reset($token = '')
{
    $token = trim((string) $token);
    if ($token === '') {
        $token = auth_input('token');
    }

    $stmt = db()->prepare(
        'SELECT id, user_id, expires_at, used_at FROM password_resets WHERE token_hash = ? LIMIT 1'
    );
    $stmt->execute([hash('sha256', $token)]);
    $reset = $stmt->fetch(PDO::FETCH_ASSOC);

    $valid = $reset
        && empty($reset['used_at'])
        && strtotime((string) $reset['expires_at']) !== false
        && strtotime((string) $reset['expires_at']) > time();

    if (!$valid) {
        flash('This reset link is invalid or has expired. Please request a new one.', 'error');
        redirect('/forgot-password');
        return null;
    }

    if (!auth_is_post()) {
        return view('pages/auth/reset', ['title' => 'Reset password — Its2Pawan AI Builder', 'token' => $token]);
    }

    if (!auth_csrf_or_back('/reset-password/' . $token)) {
        return null;
    }

    $password = (string) ($_POST['password'] ?? '');
    $confirm  = (string) ($_POST['password_confirm'] ?? '');

    if (strlen($password) < 8) {
        flash('Password must be at least 8 characters long.', 'error');
        return view('pages/auth/reset', ['title' => 'Reset password — Its2Pawan AI Builder', 'token' => $token]);
    }
    if ($confirm !== '' && !hash_equals($password, $confirm)) {
        flash('Passwords do not match.', 'error');
        return view('pages/auth/reset', ['title' => 'Reset password — Its2Pawan AI Builder', 'token' => $token]);
    }

    $now = date('Y-m-d H:i:s');
    $upd = db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
    $upd->execute([password_hash($password, PASSWORD_DEFAULT), (int) $reset['user_id']]);

    $upd = db()->prepare('UPDATE password_resets SET used_at = ? WHERE user_id = ? AND used_at IS NULL');
    $upd->execute([$now, (int) $reset['user_id']]);

    flash('Your password has been reset. Please log in.', 'success');
    redirect('/login');
    return null;
}

/* --------------------------------------------------------------- dashboard */

function page_dashboard()
{
    require_login();
    $user = auth_user_array(current_user());
    if ($user && isset($user['id'])) {
        $user = auth_fresh_user((int) $user['id']) ?? $user;
    }

    $userId = (int) ($user['id'] ?? 0);

    $stmt = db()->prepare('SELECT COUNT(*) FROM projects WHERE user_id = ?');
    $stmt->execute([$userId]);
    $projectCount = (int) $stmt->fetchColumn();

    $stmt = db()->prepare(
        'SELECT id, name, type, mode, status, created_at, updated_at FROM projects
         WHERE user_id = ? ORDER BY id DESC LIMIT 5'
    );
    $stmt->execute([$userId]);
    $recentProjects = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = db()->prepare(
        'SELECT amount, reason, created_at FROM credit_transactions
         WHERE user_id = ? ORDER BY id DESC LIMIT 5'
    );
    $stmt->execute([$userId]);
    $recentTransactions = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return view('pages/dashboard', [
        'title' => 'Dashboard — Its2Pawan AI Builder',
        'user'                => $user,
        'credits'             => (int) ($user['credits'] ?? 0),
        'projectCount'        => $projectCount,
        'projects_count'      => $projectCount,
        'recentProjects'      => $recentProjects,
        'recent_projects'     => $recentProjects,
        'recentTransactions'  => $recentTransactions,
        'recent_transactions' => $recentTransactions,
    ]);
}

/* ----------------------------------------------------------------- profile */

function page_profile()
{
    require_login();
    $user = auth_user_array(current_user());
    if ($user && isset($user['id'])) {
        $user = auth_fresh_user((int) $user['id']) ?? $user;
    }
    return view('pages/profile', ['title' => 'Your profile — Its2Pawan AI Builder', 'user' => $user]);
}

function profile_update()
{
    require_login();
    $user = auth_user_array(current_user());
    $userId = (int) ($user['id'] ?? 0);

    if (!auth_is_post()) {
        redirect('/profile');
        return null;
    }
    if (!auth_csrf_or_back('/profile')) {
        return null;
    }

    $stmt = db()->prepare('SELECT id, email, username, password_hash FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $current = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$current) {
        flash('Account not found.', 'error');
        redirect('/login');
        return null;
    }

    /* --- password change (only when a new password was supplied) --- */
    $newPassword = (string) ($_POST['new_password'] ?? '');
    if ($newPassword !== '') {
        $currentPassword = (string) ($_POST['current_password'] ?? '');
        $confirm         = (string) ($_POST['new_password_confirm'] ?? '');

        if (!password_verify($currentPassword, (string) $current['password_hash'])) {
            flash('Your current password is incorrect.', 'error');
            redirect('/profile');
            return null;
        }
        if (strlen($newPassword) < 8) {
            flash('New password must be at least 8 characters long.', 'error');
            redirect('/profile');
            return null;
        }
        if ($confirm !== '' && !hash_equals($newPassword, $confirm)) {
            flash('New passwords do not match.', 'error');
            redirect('/profile');
            return null;
        }

        $upd = db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
        $upd->execute([password_hash($newPassword, PASSWORD_DEFAULT), $userId]);

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        flash('Password changed successfully.', 'success');
        redirect('/profile');
        return null;
    }

    /* --- username / email --- */
    $username = auth_input('username') !== '' ? auth_input('username') : (string) $current['username'];
    $email    = auth_input('email') !== '' ? strtolower(auth_input('email')) : (string) $current['email'];

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        flash('Please enter a valid email address.', 'error');
        redirect('/profile');
        return null;
    }
    if (!preg_match('/^[A-Za-z0-9_.\-]{3,30}$/', $username)) {
        flash('Username must be 3-30 characters: letters, numbers, dot, dash or underscore.', 'error');
        redirect('/profile');
        return null;
    }

    $stmt = db()->prepare(
        'SELECT id, email, username FROM users WHERE (email = ? OR username = ?) AND id != ? LIMIT 1'
    );
    $stmt->execute([$email, $username, $userId]);
    if ($existing = $stmt->fetch(PDO::FETCH_ASSOC)) {
        flash(strtolower((string) $existing['email']) === $email
            ? 'That email is already used by another account.'
            : 'That username is already taken.', 'error');
        redirect('/profile');
        return null;
    }

    $upd = db()->prepare('UPDATE users SET username = ?, email = ? WHERE id = ?');
    $upd->execute([$username, $email, $userId]);

    flash('Profile updated.', 'success');
    redirect('/profile');
    return null;
}

/* ----------------------------------------------------------------- credits */

function page_credits()
{
    require_login();
    $user = auth_user_array(current_user());
    if ($user && isset($user['id'])) {
        $user = auth_fresh_user((int) $user['id']) ?? $user;
    }
    $userId = (int) ($user['id'] ?? 0);

    $stmt = db()->prepare(
        'SELECT id, amount, reason, created_at FROM credit_transactions
         WHERE user_id = ? ORDER BY id DESC LIMIT 100'
    );
    $stmt->execute([$userId]);
    $transactions = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $plans = db()->query(
        'SELECT id, slug, name, price, credits, features, sort FROM plans ORDER BY sort ASC, id ASC'
    )->fetchAll(PDO::FETCH_ASSOC);

    return view('pages/credits', [
        'title' => 'Credits — Its2Pawan AI Builder',
        'user'         => $user,
        'balance'      => (int) ($user['credits'] ?? 0),
        'credits'      => (int) ($user['credits'] ?? 0),
        'transactions' => $transactions,
        'plans'        => $plans,
    ]);
}
