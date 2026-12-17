<?php
declare(strict_types=1);

$indexPath = dirname(__DIR__, 2) . '/api/index.php';
$source = file_get_contents($indexPath);
if (!is_string($source)) {
    throw new RuntimeException('Unable to read API entrypoint.');
}
if (!preg_match(
    "/Access-Control-Allow-Headers:\\s*[^'\\r\\n]*\\bIdempotency-Key\\b/i",
    $source
)) {
    throw new RuntimeException('CORS preflight must allow the Idempotency-Key request header.');
}
echo "PASS: CORS allows Idempotency-Key preflight header\n";
