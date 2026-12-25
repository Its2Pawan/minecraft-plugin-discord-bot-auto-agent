<section class="hero"><div class="container">
<p class="eyebrow">Contact</p>
<h1>Talk to a human</h1>
<p class="muted">Questions about plans, credits, a build that went wrong, or buying a credit pack — send a message and we usually reply within 1–2 working days. You can also email <a href="mailto:support@rozhost.in">support@rozhost.in</a> directly.</p>
</div></section>

<section class="section"><div class="container">
<div class="grid grid-2">
<form class="form card" method="post" action="/contact">
<?= csrf_field() ?>
<label>Your name
<input class="input" type="text" name="name" maxlength="120" required autocomplete="name" placeholder="e.g. Aarav Sharma">
</label>
<label>Email
<input class="input" type="email" name="email" maxlength="190" required autocomplete="email" placeholder="you@example.com">
</label>
<label>Subject
<input class="input" type="text" name="subject" maxlength="190" placeholder="e.g. Credit pack purchase">
</label>
<label>Message
<textarea class="textarea" name="message" rows="7" minlength="10" maxlength="5000" required placeholder="Tell us what you need. If it is about a project, include the project name and what happened."></textarea>
</label>
<button class="btn" type="submit">Send message</button>
<p class="muted">Never send passwords, bot tokens or payment card details through this form.</p>
</form>
<div>
<article class="card"><h3>Buying credits</h3><p class="muted">Credits are added manually after payment confirmation. Tell us which pack from the <a href="/pricing">pricing page</a> you want and the email on your account, and we will reply with payment details.</p></article>
<article class="card"><h3>Build problems</h3><p class="muted">Include your project name, what you asked for, and the exact error message. Screenshots help; tokens and passwords never do — keep those private.</p></article>
<article class="card"><h3>Other channels</h3><p class="muted">Email: <a href="mailto:support@rozhost.in">support@rozhost.in</a><br>GitHub: <a href="https://github.com/Its2Pawan" rel="noopener">github.com/Its2Pawan</a><br>Website: <a href="https://its2pawan.us.ci" rel="noopener">its2pawan.us.ci</a></p></article>
</div>
</div>
</div></section>
