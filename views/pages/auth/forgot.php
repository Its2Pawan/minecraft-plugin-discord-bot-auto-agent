<?php /** Forgot-password form. Expects: $old = ['email' => ''] */ ?>
<section class="section">
    <div class="container">
        <div class="card">
            <h1>Forgot your password?</h1>
            <p class="muted">Enter your account email and we will send you a reset link.
                The link stays valid for 1 hour.</p>

            <form class="form" method="post" action="/forgot-password">
                <?= csrf_field() ?>

                <label for="email">Email</label>
                <input class="input" type="email" id="email" name="email" required
                       autocomplete="email"
                       value="<?= e($old['email'] ?? '') ?>"
                       placeholder="you@example.com">

                <button class="btn" type="submit">Send reset link</button>
            </form>

            <p class="muted">Remembered it? <a href="/login">Back to login</a></p>
        </div>
    </div>
</section>
