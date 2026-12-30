<?php
/**
 * Router for PHP's built-in server, used only by tests/http/run.php.
 * Mirrors the Apache rules: strips the local /safari-zangu prefix, serves
 * public/*.php for root pages, and api/ admin/ files in place.
 */
$root = dirname(__DIR__, 2);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
if (str_starts_with($path, '/safari-zangu')) $path = substr($path, strlen('/safari-zangu')) ?: '/';
if ($path === '/') $path = '/index.php';
if (str_contains($path, '..')) { http_response_code(400); exit; }
$candidates = [$root . '/public' . $path, $root . $path];
foreach ($candidates as $f) {
    if (is_file($f)) {
        if (!str_ends_with($f, '.php')) {
            $types = ['css' => 'text/css', 'js' => 'application/javascript', 'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'];
            header('Content-Type: ' . ($types[pathinfo($f, PATHINFO_EXTENSION)] ?? 'application/octet-stream'));
            readfile($f);
            return true;
        }
        $_SERVER['SCRIPT_NAME'] = '/safari-zangu' . substr($f, strlen($root));
        $_SERVER['SCRIPT_FILENAME'] = $f;
        chdir(dirname($f));
        require $f;
        return true;
    }
}
http_response_code(404);
echo 'Not found';
