<?php

declare(strict_types=1);

/**
 * Front controller: every request that isn't a static file comes through here.
 */

use BroChat\App;
use BroChat\Auth\Session;
use BroChat\Http\Request;

// Under `php -S`, let the built-in server deliver static files itself.
if (PHP_SAPI === 'cli-server') {
    $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    if (is_string($path) && $path !== '/' && is_file(__DIR__ . $path)) {
        return false;
    }
}

/** @var App $app */
$app = require dirname(__DIR__) . '/bootstrap.php';

ini_set('display_errors', $app->config->debug ? '1' : '0');

$request = Request::fromGlobals();
$session = Session::startNative(
    $app->config->sessionDir(),
    $app->config->sessionDays * 86400,
    $request->isHttps(),
);

$app->handle($request, $session)->send();
