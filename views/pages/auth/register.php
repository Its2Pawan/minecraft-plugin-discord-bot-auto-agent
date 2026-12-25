<?php /** Register form. Expects: $old = ['email' => '', 'username' => ''] */ ?>
<section class="section">
    <div class="container">
        <div class="card">
            <h1>Create your account</h1>
            <p class="muted">Start building with free signup credits. No card required.</p>

            <form class="form" method="post" action="/register">
                <?= csrf_field() ?>

                <label for="username">Username</label>
                <input class="input" type="text" id="username" name="username" required
                       minlength="3" maxlength="30" autocomplete="username"
                       pattern="[A-Za-z0-9_.\-]{3,30}"
                       value="<?= e($old['username'] ?? '') ?>"
                       placeholder="e.g. pawan_dev">

                <label for="email">Email</label>
                <input class="input" type="email" id="email" name="email" required
                       autocomplete="email"
                       value="<?= e($old['email'] ?? '') ?>"
                       placeholder="you@example.com">

                <label for="password">Password</label>
                <input class="input" type="password" id="password" name="password" required
                       minlength="8" autocomplete="new-password"
                       placeholder="At least 8 characters">

                <label for="password_confirm">Confirm password</label>
                <input class="input" type="password" id="password_confirm" name="password_confirm" required
                       minlength="8" autocomplete="new-password"
                       placeholder="Repeat your password">

                <button class="btn" type="submit">Create account</button>
            </form>

            <p class="muted">Already have an account? <a href="/login">Log in</a></p>
        </div>
    </div>
</section>
