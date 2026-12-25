<?php $plans = $plans ?? []; ?>
<script type="application/ld+json">
<?= json_encode([
  '@context' => 'https://schema.org',
  '@type' => 'SoftwareApplication',
  'name' => 'Its2Pawan AI Builder',
  'applicationCategory' => 'DeveloperApplication',
  'operatingSystem' => 'Web',
  'description' => 'Turn a plain-language prompt into a real project — Paper plugins, Discord bots, websites, APIs and tools — with plan checkpoints and an auto-fix loop.',
  'author' => ['@type' => 'Person', 'name' => 'Pawan Kumar', 'url' => 'https://its2pawan.us.ci'],
], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?>
</script>

<section class="hero">
  <div class="container">
    <p class="eyebrow">Its2Pawan AI Builder</p>
    <h1>Describe it. Build it. Ship it.</h1>
    <p class="muted">Tell the builder what you want in plain language. It plans the project, shows you the plan at a checkpoint, generates the full multi-file codebase, runs an auto-fix loop on errors, and hands you a downloadable project you actually own.</p>
    <p>
      <a class="btn" href="/register">Start building</a>
      <a class="btn btn-ghost" href="/docs/getting-started">Read the guide</a>
    </p>
    <div class="card">
      <p class="mono muted">// example prompt</p>
      <p class="mono">"Build a Paper plugin for Minecraft 1.21: /home set, /home tp with a 3-second warmup, a 60-second cooldown, max 3 homes per player, stored in SQLite, with a config.yml for every message."</p>
      <p class="muted">Plan checkpoint &rarr; files generated &rarr; build checked &rarr; errors auto-fixed &rarr; zip ready to download.</p>
    </div>
    <div class="stats">
      <div><strong>5</strong><span>project types</span></div>
      <div><strong>Plan</strong><span>checkpoint before code</span></div>
      <div><strong>Auto-fix</strong><span>error repair loop</span></div>
      <div><strong>Full zip</strong><span>you own the code</span></div>
    </div>
  </div>
<div class="container"><div class="card"><h2>Bring Your Own Key</h2><p>BYOK: add your own free API key from 30+ providers and build unlimited — no paid plan needed. Free plan includes 1 successful build per day.</p><p><a class="btn" href="/settings/api-keys">Add API key</a> <a class="btn btn-ghost" href="/docs/byok-api-keys">BYOK guide</a></p></div></div></section>

<section class="section">
  <div class="container">
    <p class="eyebrow">Why builders use it</p>
    <h2>Not a snippet. A whole project.</h2>
    <div class="grid grid-3">
      <article class="card"><h3>Plan checkpoint</h3><p class="muted">Before a single file is written, you see the file list, features and assumptions — and you can correct the plan while it is still cheap to change.</p></article>
      <article class="card"><h3>Multi-file generation</h3><p class="muted">Real project structure: entry points, config files, commands, listeners, README and build files — not one giant paste-me file.</p></article>
      <article class="card"><h3>Auto-fix loop</h3><p class="muted">When a build or syntax check fails, the builder reads the error, patches the code and re-checks instead of handing you a broken zip.</p></article>
      <article class="card"><h3>Iterate in chat</h3><p class="muted">Ask for changes in plain language — "add a cooldown", "make the messages Hindi" — and get an updated project, not a fresh start.</p></article>
      <article class="card"><h3>Credit-based, honest</h3><p class="muted">You spend credits per build. No subscription trap, no auto-renewal. Credits are added manually after payment confirmation.</p></article>
      <article class="card"><h3>You own the output</h3><p class="muted">Downloaded code is yours to use, modify and ship, subject to the <a href="/legal/terms">Terms</a> and <a href="/legal/acceptable-use">Acceptable Use Policy</a>.</p></article>
    </div>
  </div>
</section>

<section class="section">
  <div class="container">
    <p class="eyebrow">How it works</p>
    <h2>Four steps from idea to download</h2>
    <div class="grid grid-2">
      <article class="card"><span class="badge">Step 1</span><h3>Describe</h3><p class="muted">Pick a project type and write what you want: features, commands, versions, storage, style. Specific prompts build better projects.</p></article>
      <article class="card"><span class="badge">Step 2</span><h3>Approve the plan</h3><p class="muted">Review the proposed structure and feature list at the checkpoint. Edit anything before generation starts and credits are spent.</p></article>
      <article class="card"><span class="badge">Step 3</span><h3>Generate &amp; auto-fix</h3><p class="muted">Files are generated, checked, and repaired in an auto-fix loop until the project is consistent or the loop reports exactly what needs your input.</p></article>
      <article class="card"><span class="badge">Step 4</span><h3>Download &amp; ship</h3><p class="muted">Download the zip, follow the included README, deploy it on your server or host, then iterate whenever you want changes.</p></article>
    </div>
  </div>
</section>

<section class="section">
  <div class="container">
    <p class="eyebrow">Project types</p>
    <h2>Five kinds of projects, one prompt box</h2>
    <div class="grid grid-3">
      <article class="card"><h3>Minecraft Paper plugins</h3><p class="muted">Commands, listeners, GUIs, config, storage and plugin.yml — ready to compile and drop into your plugins folder. See the <a href="/docs/paper-plugin-guide">Paper plugin guide</a>.</p></article>
      <article class="card"><h3>Discord bots</h3><p class="muted">Slash commands, embeds, moderation and music-ready structure with safe token handling via environment variables. See the <a href="/docs/discord-bot-guide">Discord bot guide</a>.</p></article>
      <article class="card"><h3>Websites</h3><p class="muted">Landing pages, portfolios and small business sites with semantic HTML, responsive layout and real content sections.</p></article>
      <article class="card"><h3>APIs &amp; backends</h3><p class="muted">REST endpoints, auth, database models and validation with a clean folder layout you can extend.</p></article>
      <article class="card"><h3>Tools &amp; scripts</h3><p class="muted">CLI utilities, automation scripts and converters that do one job properly, with usage docs included.</p></article>
      <article class="card"><h3>Not sure?</h3><p class="muted">Start with the <a href="/docs/getting-started">Getting Started guide</a> — it walks through your first build in a few minutes.</p></article>
    </div>
  </div>
</section>

<section class="section">
  <div class="container">
    <p class="eyebrow">Use cases</p>
    <h2>What people build with it</h2>
    <div class="grid grid-3">
      <article class="card"><h3>Server owners</h3><p class="muted">A custom homes, kits or economy plugin tuned to your server instead of bending a public plugin to fit.</p></article>
      <article class="card"><h3>Community admins</h3><p class="muted">A Discord bot with your server's rules, welcome flow, ticket system and moderation commands.</p></article>
      <article class="card"><h3>Freelancers &amp; learners</h3><p class="muted">A working first version to study, extend and ship — with a README that explains how it fits together.</p></article>
    </div>
  </div>
</section>

<section class="section">
  <div class="container">
    <p class="eyebrow">Pricing preview</p>
    <h2>Credits, not subscriptions</h2>
    <?php if ($plans): ?>
    <div class="grid grid-3">
      <?php foreach ($plans as $plan): ?>
      <article class="card">
        <?php if (!empty($plan['is_popular'])): ?><span class="badge">Popular</span><?php endif; ?>
        <h3><?= e($plan['name']) ?></h3>
        <?php if ($plan['description'] !== ''): ?><p class="muted"><?= e($plan['description']) ?></p><?php endif; ?>
        <?php if ($plan['price_inr'] !== null): ?><p><strong>&#8377;<?= e(number_format($plan['price_inr'], 0)) ?></strong><?php if ($plan['billing_period'] !== ''): ?> <span class="muted">/ <?= e($plan['billing_period']) ?></span><?php endif; ?></p><?php endif; ?>
        <?php if ($plan['credits'] !== null): ?><p class="mono"><?= e((string) $plan['credits']) ?> credits</p><?php endif; ?>
        <p><a class="btn btn-ghost" href="/pricing">See details</a></p>
      </article>
      <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div class="card"><p class="muted">Plans are being configured right now. Check the <a href="/pricing">pricing page</a> or email <a href="mailto:support@rozhost.in">support@rozhost.in</a> for current credit packs.</p></div>
    <?php endif; ?>
  </div>
</section>

<section class="section">
  <div class="container">
    <p class="eyebrow">FAQ</p>
    <h2>Common questions</h2>
    <div class="faq">
      <details><summary>Do I own the code it generates?</summary><p class="muted">Yes. Code you download is yours to use, modify and ship, as set out in the <a href="/legal/terms">Terms of Service</a>. You are responsible for reviewing it before production use.</p></details>
      <details><summary>What happens if the build has errors?</summary><p class="muted">The auto-fix loop reads the error output, patches the affected files and re-checks. If it cannot resolve something, it tells you exactly what is blocked instead of silently shipping broken code.</p></details>
      <details><summary>How do credits work?</summary><p class="muted">Each build or major iteration spends credits from your balance. Credits are added manually by an admin after payment confirmation — there is no automatic payment gateway and no auto-renewal. See <a href="/docs/credits-and-plans">Credits and Plans</a>.</p></details>
      <details><summary>Can I ask for changes after downloading?</summary><p class="muted">Yes. Open the project and describe the change. Iterations build on your existing files rather than regenerating everything from scratch.</p></details>
      <details><summary>What am I not allowed to build?</summary><p class="muted">Malware, spam tools, credential stealers, DDoS tools and anything else listed in the <a href="/legal/acceptable-use">Acceptable Use Policy</a>. Such projects are refused and accounts can be suspended.</p></details>
    </div>
  </div>
</section>

<section class="section">
  <div class="container">
    <div class="card">
      <h2>Your next project is one prompt away</h2>
      <p class="muted">Create an account, describe what you want, approve the plan, and download a project you own.</p>
      <p><a class="btn" href="/register">Create free account</a> <a class="btn btn-ghost" href="/pricing">View pricing</a></p>
    </div>
  </div>
</section>
