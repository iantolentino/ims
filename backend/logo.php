<?php
// The company logo. An uploaded one is kept in uploads/, outside the public folder, and sent by public/logo.php.
const LOGO_FILE = __DIR__ . '/../uploads/logo';
const LOGO_TYPES = ['image/png', 'image/jpeg', 'image/webp']; // no SVG, because it can contain scripts
const LOGO_MAX_BYTES = 1024 * 1024;

// $up is the way back to the public folder, such as "../" on the sign-in page.
function logoImage(string $class = '', string $up = ''): string {
    $own = is_file(LOGO_FILE);
    $address = $own ? 'logo.php?v=' . filemtime(LOGO_FILE) : 'frontend/logo.png';
    // The side bar follows the theme, so the original logo has a lighter copy for dark. An uploaded one gets a white plate there.
    if ($class === 'brandlogo') return $own ? "<img class=\"plate\" src=\"$address\" alt=\"Company logo\">"
        : '<img class="on-light" src="frontend/logo.png" alt="Strata Staff"><img class="on-dark" src="frontend/logo-dark.png" alt="Strata Staff">';
    return "<img class=\"$class\" src=\"$up$address\" alt=\"" . ($own ? 'Company logo' : 'Strata Staff') . '">';
}

function saveLogo(mixed $file): void {
    $problem = is_array($file) && is_int($file['error'] ?? null) ? $file['error'] : UPLOAD_ERR_NO_FILE;
    if ($problem === UPLOAD_ERR_NO_FILE) throw new Exception('Choose an image first.');
    if (in_array($problem, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || ($file['size'] ?? 0) > LOGO_MAX_BYTES) throw new Exception('The image is too large. Use one up to 1 MB.');
    if ($problem !== UPLOAD_ERR_OK) throw new RuntimeException("Logo upload failed with code $problem.");
    // The type is read from the image itself, not from its name.
    $image = @getimagesize($file['tmp_name']);
    if (!$image || !in_array($image['mime'], LOGO_TYPES, true)) throw new Exception('Use a PNG, JPG or WebP image.');
    if (max($image[0], $image[1]) > 4000) throw new Exception('The image is too large. Use one up to 4000 pixels wide and tall.');
    if (!is_dir(dirname(LOGO_FILE))) mkdir(dirname(LOGO_FILE));
    if (!move_uploaded_file($file['tmp_name'], LOGO_FILE)) throw new RuntimeException('Could not save the logo.');
    audit('Logo changed');
}

function useOriginalLogo(): void {
    if (!is_file(LOGO_FILE)) return;
    if (!unlink(LOGO_FILE)) throw new RuntimeException('Could not remove the logo.');
    audit('Logo changed back to the original');
}
