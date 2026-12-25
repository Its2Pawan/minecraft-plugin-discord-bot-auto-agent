<?php /** Login form. Expects: $old = ['email' => ''] */ ?>
<section class="section">
    <div class="container">
        <div class="card">
            <h1>Welcome back</h1>
            <p class="muted">Log in to continue building your projects.</p>

            <form class="form" method="post" action="/login">
                <?= csrf_field() ?>

                <label for="email">Email or username</label>
                <input class="input" type="text" id="email" name="email" required
                       autocomplete="username"
                       value="<?= e($old['email'] ?? '') ?>"
                       placeholder="you@example.com">

                <label for="password">Password</label>
                <input class="input" type="password" id="password" name="password" required
                       autocomplete="current-password"
                       placeholder="Your password">

                <button class="btn" type="submit">Log in</button>
            </form>

            <p class="muted"><a href="/forgot-password">Forgot your password?</a></p>
            <p class="muted">New here? <a href="/register">Create an account</a></p>
        </div>
    </div>
</section>
