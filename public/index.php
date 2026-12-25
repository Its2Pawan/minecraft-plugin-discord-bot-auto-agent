<?php
/**
 * Its2Pawan AI Builder — front controller.
 *
 * Every request enters here: bootstrap the app, then dispatch the router.
 * With PHP's built-in server (php -S localhost:8000 -t public), returning
 * false hands existing static files (public/assets/...) back to the server.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
require BASE_PATH . '/src/app.php';

if (app_dispatch() === false) {
    return false;
}
