<?php

declare(strict_types=1);

use App\Controllers\AuthController;
use App\Controllers\HealthController;
use App\Controllers\MatchController;
use App\Controllers\MeController;
use App\Http\ApiException;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;

date_default_timezone_set('UTC');
ini_set('display_errors', '0');
error_reporting(E_ALL);

$src = dirname(__DIR__) . '/src';
spl_autoload_register(static function (string $class) use ($src): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = $src . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

$request = Request::fromGlobals();
$router = new Router();

$authController = new AuthController();
$meController = new MeController();
$matchController = new MatchController();
$healthController = new HealthController();

$router->get('/api/health', static fn () => $healthController->show());
$router->post('/api/auth/signup', static fn (Request $request) => $authController->signup($request));
$router->post('/api/auth/login', static fn (Request $request) => $authController->login($request));
$router->get('/api/me', static fn (Request $request) => $meController->show($request));
$router->get('/api/matches', static fn (Request $request) => $matchController->index($request));
$router->post('/api/matches', static fn (Request $request) => $matchController->store($request));

try {
    $router->dispatch($request);
} catch (ApiException $e) {
    Response::error($e->status, $e->errorCode, $e->getMessage());
} catch (Throwable $e) {
    error_log('Unhandled API error: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
    Response::error(500, 'INTERNAL_ERROR', 'An unexpected server error occurred.');
}
