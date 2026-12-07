<?php
declare(strict_types=1);

/**
 * Private production error logger.
 * Writes PHP/runtime/API failures to private/error.log (never web-accessible).
 */
$__3foodLogFile = __DIR__ . '/error.log';
ini_set('log_errors', '1');
ini_set('display_errors', '0');
ini_set('error_log', $__3foodLogFile);

if (!function_exists('threefood_write_error_log')) {
    function threefood_write_error_log(string $level, string $message, ?string $file = null, ?int $line = null): void {
        $logFile = __DIR__ . '/error.log';

        // Rotate a bounded log before it grows without limit.
        clearstatcache(true, $logFile);
        if (is_file($logFile) && filesize($logFile) >= 2 * 1024 * 1024) {
            $archive = $logFile . '.1';
            if (is_file($archive)) @unlink($archive);
            @rename($logFile, $archive);
        }

        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'CLI'));
        $path = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?? '');
        $entry = sprintf(
            "[%s] [%s] [%s %s] %s%s\n",
            date('Y-m-d H:i:s'),
            $level,
            $method,
            $path !== '' ? $path : '-',
            trim($message),
            $file !== null ? sprintf(' in %s:%d', $file, $line ?? 0) : ''
        );

        $newFile = !is_file($logFile);
        @file_put_contents($logFile, $entry, FILE_APPEND | LOCK_EX);
        if ($newFile && is_file($logFile)) @chmod($logFile, 0600);
    }
}

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) return false;
    threefood_write_error_log('PHP', $message, $file, $line);
    return false; // Preserve PHP's normal error handling as well.
});

set_exception_handler(static function (Throwable $exception): void {
    threefood_write_error_log(
        'UNCAUGHT ' . get_class($exception),
        $exception->getMessage(),
        $exception->getFile(),
        $exception->getLine()
    );

    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
    }
    echo json_encode([
        'ok' => false,
        'error' => 'internal_server_error',
        'message' => 'خطای داخلی سرور رخ داده است. گزارش خطا ثبت شد.'
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
});

register_shutdown_function(static function (): void {
    $last = error_get_last();
    if (!$last) return;

    $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
    if (!in_array($last['type'], $fatalTypes, true)) return;

    threefood_write_error_log(
        'FATAL',
        (string)$last['message'],
        (string)$last['file'],
        (int)$last['line']
    );
});
