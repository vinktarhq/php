<?php

declare(strict_types=1);

/*
 * A stand-in for ingest under `php -S`, for CurlTransportTest. The first path segment picks how it
 * answers; every request is appended to the file named by VINKTAR_TEST_LOG.
 */

$requestUri = $_SERVER['REQUEST_URI'] ?? '/';
$uri = parse_url(is_string($requestUri) ? $requestUri : '/', \PHP_URL_PATH);
$uri = is_string($uri) ? $uri : '/';
$log = getenv('VINKTAR_TEST_LOG');
$raw = (string) file_get_contents('php://input');
$encoding = is_string($_SERVER['HTTP_CONTENT_ENCODING'] ?? null) ? $_SERVER['HTTP_CONTENT_ENCODING'] : '';
$body = $encoding === 'gzip' ? gzdecode($raw) : $raw;

if (is_string($log) && $log !== '') {
    file_put_contents($log, json_encode([
        'uri' => $uri,
        'key' => $_SERVER['HTTP_X_VINKTAR_KEY'] ?? null,
        'encoding' => $encoding,
        'agent' => $_SERVER['HTTP_USER_AGENT'] ?? null,
        'expect' => $_SERVER['HTTP_EXPECT'] ?? null,
        'body' => json_decode(is_string($body) ? $body : '', true),
    ])."\n", \FILE_APPEND | \LOCK_EX);
}

$mode = explode('/', trim($uri, '/'))[0];
if (str_starts_with($mode, 'logs-')) {
    // Only the log endpoint misbehaves; events and errors next to it are accepted as usual.
    $mode = str_ends_with($uri, '/v1/logs') ? $mode : 'ok';
}

switch ($mode) {
    case 'logs-ok':
        http_response_code(200);
        echo '{}';
        break;

    case 'logs-partial':
        http_response_code(200);
        echo '{"partialSuccess":{"rejectedLogRecords":"2","errorMessage":"too old"}}';
        break;

    case 'logs-forbidden':
        http_response_code(403);
        echo '{"code":7,"message":"forbidden"}';
        break;

    case 'logs-limited':
        http_response_code(429);
        header('Retry-After: 86400');
        echo '{"code":8,"message":"monthly_cap_exceeded"}';
        break;

    case 'logs-hang':
        sleep(5);
        break;

    case 'redirect':
        http_response_code(307);
        header('Location: /target/v1/batch');
        break;

    case 'ratelimit':
        http_response_code(429);
        header('Content-Type: application/json');
        header('Retry-After: 12');
        header('X-RateLimit-Categories: 12:event;identify');
        echo '{"error":"rate_limited"}';
        break;

    case 'stall':
        // The status and the first bytes arrive, and the rest does not.
        http_response_code(202);
        header('Content-Type: application/json');
        header('Content-Length: 64');
        echo '{"rece';
        flush();
        sleep(3);
        echo 'ived":1}';
        break;

    case 'slow':
        sleep(3);
        http_response_code(202);
        echo '{}';
        break;

    default:
        http_response_code(202);
        header('Content-Type: application/json');
        echo '{"received":1,"rejected":0,"errors":[]}';
}
