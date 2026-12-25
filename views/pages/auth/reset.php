<?php /** Reset-password form. Expects: $token (string) */ ?>
<section class="section">
    <div class="container">
        <div class="card">
            <h1>Set a new password</h1>
            <p class="muted">Choose a strong password of at least 8 characters.</p>

            <form class="form" method="post" action="/reset-password/<?= e($token ?? '') ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="token" value="<?= e($token ?? '') ?>">

                <label for="password">New password</label>
                <input class="input" type="password" id="password" name="password" required
                       minlength="8" autocomplete="new-password"
                       placeholder="At least 8 characters">

                <label for="password_confirm">Confirm new password</label>
                <input class="input" type="password" id="password_confirm" name="password_confirm" required
                       minlength="8" autocomplete="new-password"
                       placeholder="Repeat your new password">

                <button class="btn" type="submit">Reset password</button>
            </form>

            <p class="muted"><a href="/login">Back to login</a></p>
        </div>
    </div>
</section>
