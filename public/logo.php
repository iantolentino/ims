<?php
// Sends the uploaded logo. It needs no sign-in, because the sign-in page shows it too.
require __DIR__ . '/../backend/logo.php';
$image = is_file(LOGO_FILE) ? getimagesize(LOGO_FILE) : false;
if (!$image || !in_array($image['mime'], LOGO_TYPES, true)) { http_response_code(404); exit; }
header('Content-Type: ' . $image['mime']);
header('Content-Length: ' . filesize(LOGO_FILE));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=31536000'); // the address changes with every new logo
readfile(LOGO_FILE);
