<?php

$publicPath = getcwd();
$uri = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '');

// Block anonymous direct reads of legacy files in the public storage symlink.
if (preg_match('#^/storage/kyc(?:/|$)#i', $uri)) {
    http_response_code(404);
    exit;
}

if ($uri !== '/' && file_exists($publicPath.$uri)) {
    return false;
}

require_once $publicPath.'/index.php';
