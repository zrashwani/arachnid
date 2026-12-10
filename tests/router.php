<?php

/**
 * Router for the PHP built-in web server used by the test suite.
 *
 * Serves existing files as-is and answers 404 for anything else. Since
 * PHP 8.6 the built-in server falls back to the docroot's index.html for
 * many missing paths, which would hide broken links from the crawler tests.
 */

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$file = rtrim($_SERVER['DOCUMENT_ROOT'], '/\\') . $path;

if (is_file($file)) {
    return false; // let the built-in server serve the file
}

http_response_code(404);
header('Content-Type: text/html; charset=UTF-8');
echo '<html><head><title>Not Found</title></head><body><h1>Not Found</h1></body></html>';
