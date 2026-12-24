<?php
declare(strict_types=1);

// LOCAL only. The generated static directory is the only public webroot.
if (PHP_SAPI !== 'cli-server' || ($_SERVER['HTTP_HOST'] ?? '') !== '127.0.0.1:8080') {
    http_response_code(403);
    exit('Use http://127.0.0.1:8080 locally.');
}
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (!is_string($path) || !preg_match('~^/[a-zA-Z0-9_./-]*$~D', $path)
    || str_contains($path, '//')
    || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path)) {
    http_response_code(404);
    exit('Not found.');
}
if (str_starts_with($path, '/api/')) {
    // Reuse the existing explicit API allowlist and environment guards.
    require __DIR__ . '/../../scripts/dev-router.php';
    exit;
}
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET','HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}
$root = realpath(__DIR__ . '/../dist');
$requested = $root . $path;
if (is_dir($requested)) {
    if (!str_ends_with($path, '/')) {
        header('Location: ' . $path . '/', true, 308);
        exit;
    }
    $requested .= 'index.html';
}
$file = realpath($requested);
$types = ['html'=>'text/html; charset=utf-8','css'=>'text/css; charset=utf-8','js'=>'text/javascript; charset=utf-8','mjs'=>'text/javascript; charset=utf-8','webp'=>'image/webp','png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','json'=>'application/json; charset=utf-8'];
$type = $file ? ($types[pathinfo($file, PATHINFO_EXTENSION)] ?? null) : null;
if (!$root || !$file || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) || !is_file($file) || !$type) {
    http_response_code(404);
    exit('Pagina niet gevonden.');
}
header('Content-Type: ' . $type);
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' https:; connect-src 'self'; form-action 'self' https://accounts.google.com; base-uri 'none'; frame-ancestors 'none'");
if ($_SERVER['REQUEST_METHOD'] === 'GET') readfile($file);
