<?php
// The router of PHP's built-in server for HttpTest: it answers what it got.

declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/slow') {
    sleep(3);
}
if ($path === '/redirect') {
    header('Location: /elsewhere', true, 302);
    return true;
}
http_response_code($path === '/missing' ? 404 : 200);
header('Content-Type: application/json');
header('Idempotent-Replayed: true');
echo json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'path' => $path,
    'query' => $_SERVER['QUERY_STRING'] ?? '',
    'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? '',
    'idempotency_key' => $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '',
    'body' => file_get_contents('php://input'),
]);
return true;
