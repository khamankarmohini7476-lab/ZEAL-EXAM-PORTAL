<?php
/**
 * EPAP - Application Bootstrap
 */
declare(strict_types=1);

define('EPAP_ROOT', dirname(__DIR__));

// Simple PSR-4 autoloader for App\ namespace
spl_autoload_register(function (string $class): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $rel = substr($class, strlen($prefix));
    $file = EPAP_ROOT . '/app/' . str_replace('\\', '/', $rel) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

use App\Core\Database;
use App\Core\Env;
use App\Core\Logger;
use App\Core\Mailer;
use App\Core\Response;
use App\Core\Settings;

Env::load(EPAP_ROOT . '/.env');

date_default_timezone_set('Asia/Kolkata');

ini_set('display_errors', '0');
ini_set('log_errors', '1');
$logDir = EPAP_ROOT . '/storage/logs';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0775, true);
}
ini_set('error_log', $logDir . '/php_errors.log');

// Helper: detect HTTPS honoring X-Forwarded-Proto only if TRUSTED_PROXIES is configured
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['SERVER_PORT'] ?? '') === '443');

$trustedProxiesRaw = trim((string) Env::get('TRUSTED_PROXIES', ''));
if (!$isHttps && $trustedProxiesRaw !== '') {
    $trusted = array_map('trim', explode(',', $trustedProxiesRaw));
    $remoteIp = $_SERVER['REMOTE_ADDR'] ?? '';
    if ($remoteIp !== '' && in_array($remoteIp, $trusted, true)) {
        $xfp = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
        if ($xfp === 'https') {
            $isHttps = true;
        }
    }
}
define('EPAP_IS_HTTPS', $isHttps);

// Central exception & error handlers for HTTP requests
if (PHP_SAPI !== 'cli') {
    set_exception_handler(function (Throwable $e): void {
        Logger::error('Uncaught exception: ' . $e->getMessage(), [
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ]);
        if (!headers_sent()) {
            Response::error('An internal server error occurred.', 500);
        }
    });

    set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    });

    // Startup self-check warnings
    if (Env::isLocal() && EPAP_IS_HTTPS) {
        Logger::info('Warning: APP_ENV is set to local while serving over HTTPS.');
    }

    // Production readiness check before login
    $reqPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
    if (Env::isProduction() && str_ends_with($reqPath, '/auth/login')) {
        if (!Mailer::isSmtpConfigured()) {
            Logger::error('Production startup check failed: SMTP is not configured.');
            Response::error('Portal sign-in is unavailable: SMTP email delivery is not configured. Contact your administrator.', 503);
        }
        try {
            Database::getConnection()->query('SELECT 1');
        } catch (Throwable $e) {
            Logger::error('Production startup check failed: Database unreachable.');
            Response::error('Portal sign-in is unavailable: Database is unreachable. Contact your administrator.', 503);
        }
    }

    // Hardened session configuration (timeout from settings or .env)
    $envLifetime = (int) Env::get('SESSION_LIFETIME', '7200');
    $lifetime = (int) Settings::get('session_timeout_seconds', (string) $envLifetime);
    if ($lifetime < 300) {
        $lifetime = $envLifetime > 0 ? $envLifetime : 7200;
    }
    $secure = Env::get('SESSION_SECURE', 'false') === 'true' ? true : EPAP_IS_HTTPS;

    if (session_status() === PHP_SESSION_NONE) {
        session_name('EPAP_SESSID');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.gc_maxlifetime', (string) $lifetime);
        session_start();
    }

    // Enforce idle timeout
    $now = time();
    if (isset($_SESSION['last_activity']) && ($now - (int) $_SESSION['last_activity']) > $lifetime) {
        session_unset();
        session_destroy();
        session_start();
    }
    $_SESSION['last_activity'] = $now;
}
