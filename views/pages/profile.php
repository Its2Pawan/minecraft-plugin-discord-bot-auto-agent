<?php /** Profile page. Expects: $user */ ?>
<section class="section">
    <div class="container">
        <h1>Your profile</h1>
        <p class="muted">
            Member since <?= e($user['created_at'] ?? '') ?>
            · <span class="badge"><?= e($user['role'] ?? 'user') ?></span>
            · <?= e(number_format((int) ($user['credits'] ?? 0))) ?> credits
        </p>

        <div class="grid">
            <div class="card">
                <h2>Account details</h2>
                <form class="form" method="post" action="/profile">
                    <?= csrf_field() ?>

                    <label for="username">Username</label>
                    <input class="input" type="text" id="username" name="username" required
                           minlength="3" maxlength="30" autocomplete="username"
                           pattern="[A-Za-z0-9_.\-]{3,30}"
                           value="<?= e($user['username'] ?? '') ?>">

                    <label for="email">Email</label>
                    <input class="input" type="email" id="email" name="email" required
                           autocomplete="email"
                           value="<?= e($user['email'] ?? '') ?>">

                    <button class="btn" type="submit">Save changes</button>
                </form>
            </div>

            <div class="card">
                <h2>Change password</h2>
                <form class="form" method="post" action="/profile">
                    <?= csrf_field() ?>

                    <label for="current_password">Current password</label>
                    <input class="input" type="password" id="current_password" name="current_password" required
                           autocomplete="current-password"
                           placeholder="Your current password">

                    <label for="new_password">New password</label>
                    <input class="input" type="password" id="new_password" name="new_password" required
                           minlength="8" autocomplete="new-password"
                           placeholder="At least 8 characters">

                    <label for="new_password_confirm">Confirm new password</label>
                    <input class="input" type="password" id="new_password_confirm" name="new_password_confirm" required
                           minlength="8" autocomplete="new-password"
                           placeholder="Repeat your new password">

                    <button class="btn" type="submit">Change password</button>
                </form>
            </div>
        </div>

        <div class="card">
            <h2>Session</h2>
            <form class="form" method="post" action="/logout">
                <?= csrf_field() ?>
                <button class="btn btn-ghost" type="submit">Log out</button>
            </form>
        </div>
    </div>
</section>
