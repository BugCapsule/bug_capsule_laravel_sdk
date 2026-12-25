<?php

declare(strict_types=1);

/*
 * Loopback stand-in for the ingest endpoint (php -S 127.0.0.1:<port> receiver.php).
 * Stores each decoded envelope body as a file in RECEIVER_DIR and answers
 * like BugCapsule does for accepted items. Test use only; it never stores
 * request headers. RECEIVER_DELAY_MS delays each answer.
 */

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || $path !== '/v1/envelope') {
    http_response_code(404);

    return;
}
$raw = (string) file_get_contents('php://input');
$body = strtolower($_SERVER['HTTP_CONTENT_ENCODING'] ?? '') === 'gzip' ? @gzdecode($raw) : $raw;
$envelope = is_string($body) ? json_decode($body, true) : null;
if (!is_array($envelope) || !is_array($envelope['items'] ?? null)) {
    http_response_code(400);

    return;
}
$dir = (string) getenv('RECEIVER_DIR');
if ($dir !== '' && is_dir($dir)) {
    file_put_contents($dir . '/' . sprintf('%.6f', microtime(true)) . '-' . bin2hex(random_bytes(3)) . '.json', $body);
}
$delay = (int) getenv('RECEIVER_DELAY_MS');
if ($delay > 0) {
    usleep(min($delay, 5000) * 1000); // a slow receiver (stored first, answered late)
}
header('Content-Type: application/json');
echo json_encode(['accepted' => count($envelope['items']), 'rejected' => []]);
