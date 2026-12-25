<?php
/** Named clean-URL route table. Handler definitions live in src/app.php. */
declare(strict_types=1);
function named_routes(): array {
    if (!function_exists('app_routes')) { require_once __DIR__ . '/app.php'; }
    $names = ['/' => 'home','/features'=>'features','/pricing'=>'pricing','/about'=>'about','/contact'=>'contact','/docs'=>'docs.index','/blog'=>'blog.index','/tags'=>'tags.index','/dashboard'=>'dashboard','/ai-docs'=>'ai-docs.index','/admin/ai-docs'=>'admin.ai-docs','/builder'=>'builder','/settings/api-keys'=>'settings.api-keys','/settings/security'=>'settings.security','/admin'=>'admin.dashboard','/admin/users'=>'admin.users','/admin/projects'=>'admin.projects','/admin/plans'=>'admin.plans','/admin/providers'=>'admin.providers','/admin/payments'=>'admin.payments','/admin/security'=>'admin.security','/admin/traffic'=>'admin.traffic','/admin/tags'=>'admin.tags','/admin/content'=>'admin.content','/admin/messages'=>'admin.messages','/admin/settings'=>'admin.settings','/admin/settings/cache-clear'=>'admin.settings.cache-clear','/admin/env'=>'admin.env','/admin/env/test/{which}'=>'admin.env.test','/buy-credits'=>'credits.buy','/credits'=>'credits','/profile'=>'profile','/login'=>'login','/register'=>'register','/install'=>'install','/api/health'=>'api.health','/api/providers'=>'api.providers','/sitemap.xml'=>'sitemap','/robots.txt'=>'robots'];
    $out = [];
    foreach (app_routes() as $route) {
        [$methods, $pattern, $handlers] = $route;
        $path = trim(str_replace(['#^','$#','\\.','([a-z0-9][a-z0-9-]*)','(\\d+)','([A-Za-z0-9_-]+)','(terms|privacy|refund|cookies|acceptable-use)','(smtp|ai|gateways|db|storage|all)'], ['','','.','{slug}','{id}','{token}','{slug}','{which}'], $pattern), '#');
        if ($path === '') { $path = '/'; }
        $out[] = ['name' => $names[$path] ?? trim(str_replace('/','.', $path), '.') ?: 'home', 'methods' => $methods, 'path' => $path, 'pattern' => $pattern, 'handler' => is_array($handlers) ? implode('|', $handlers) : $handlers];
    }
    return $out;
}
