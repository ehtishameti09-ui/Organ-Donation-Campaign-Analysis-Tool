<?php

/*
 * Vercel serverless entry point for the ODCAT Laravel API.
 *
 * Vercel runs PHP through the community vercel-php runtime (see ../vercel.json)
 * and routes every request here. This file is not used locally or in Docker,
 * where public/index.php is the entry point.
 *
 * Settings come from the Vercel project's Environment Variables; DEPLOYMENT.md
 * lists the ones the serverless setup needs (DOCUMENTS_DISK, CRON_SECRET, the
 * APP_*_CACHE paths, TRUSTED_PROXIES and so on).
 */

// The filesystem is read-only except /tmp, so Laravel's storage lives there.
// It is wiped between cold starts, which is why uploads use the database disk.
$storage = '/tmp/storage';
foreach (['app/private', 'app/public', 'framework/cache/data', 'framework/sessions', 'framework/views', 'logs'] as $dir) {
    if (!is_dir("$storage/$dir")) {
        @mkdir("$storage/$dir", 0777, true);
    }
}

// The function lives at /api/index.php, so Symfony would treat "/api" as the base
// path and strip it from every route. Present the script as sitting at the root.
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/../public/index.php';

define('LARAVEL_START', microtime(true));
require __DIR__ . '/../vendor/autoload.php';

$app = require_once __DIR__ . '/../bootstrap/app.php';
$app->useStoragePath($storage);
$app->handleRequest(Illuminate\Http\Request::capture());
