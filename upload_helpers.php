<?php

/**
 * Shared, hardened image-upload helper.
 *
 * Uploads are validated by real content (finfo + getimagesize), renamed to a
 * random hash, and stored with an extension derived from the detected MIME
 * type. The original client filename is never used, so a file cannot be given
 * an executable extension. The uploads/ tree also has a .htaccess that blocks
 * script execution as defence in depth.
 */

const UPLOAD_MAX_IMAGE_BYTES = 5 * 1024 * 1024;
const UPLOAD_MAX_IMAGE_PIXELS = 20000000;
const UPLOAD_MAX_IMAGE_DIMENSION = 12000;

function upload_image_mime_map(): array
{
    return [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];
}

function upload_detect_mime(string $path): string
{
    if (!is_file($path)) {
        return '';
    }

    if (class_exists('finfo')) {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($path);
        if (is_string($mime) && $mime !== '') {
            return $mime;
        }
    }

    if (function_exists('mime_content_type')) {
        $mime = mime_content_type($path);
        if (is_string($mime)) {
            return $mime;
        }
    }

    return '';
}

/**
 * Validate and persist an uploaded image.
 *
 * @param array  $file   Entry from $_FILES.
 * @param string $subdir Directory under uploads/ (e.g. "profile_photos").
 * @param string $prefix Safe, non-secret filename prefix.
 *
 * @return string|null Web-relative path on success, null on any validation or
 *                     storage failure.
 */
function upload_store_image(array $file, string $subdir, string $prefix = 'img'): ?string
{
    if (!isset($file['error']) || is_array($file['error'])) {
        return null;
    }

    $error = (int) $file['error'];
    if ($error !== UPLOAD_ERR_OK) {
        return null;
    }

    $tmpPath = (string) ($file['tmp_name'] ?? '');
    if ($tmpPath === '' || strpos($tmpPath, "\0") !== false || !is_uploaded_file($tmpPath) || !is_file($tmpPath)) {
        return null;
    }

    // Read the real on-disk size; the client-supplied size can be forged.
    $size = @filesize($tmpPath);
    if ($size === false || $size <= 0 || $size > UPLOAD_MAX_IMAGE_BYTES) {
        return null;
    }

    $mimeMap = upload_image_mime_map();

    // 1. Detect the real MIME type from file content, never the client name.
    $detectedMime = upload_detect_mime($tmpPath);
    if (!isset($mimeMap[$detectedMime])) {
        return null;
    }

    // 2. Confirm the header parses as an image and grant no oversized canvas.
    $imageInfo = @getimagesize($tmpPath);
    if ($imageInfo === false) {
        return null;
    }

    $width = (int) ($imageInfo[0] ?? 0);
    $height = (int) ($imageInfo[1] ?? 0);
    if (
        $width <= 0 || $height <= 0
        || $width > UPLOAD_MAX_IMAGE_DIMENSION
        || $height > UPLOAD_MAX_IMAGE_DIMENSION
        || ($width * $height) > UPLOAD_MAX_IMAGE_PIXELS
    ) {
        return null;
    }

    // 3. Both detectors must agree, and the type must be an allowed image.
    $imageMime = (string) ($imageInfo['mime'] ?? '');
    $imageType = (int) ($imageInfo[2] ?? 0);
    $allowedTypes = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP];
    if (!isset($mimeMap[$imageMime]) || $imageMime !== $detectedMime || !in_array($imageType, $allowedTypes, true)) {
        return null;
    }

    // 4. Keep the subdirectory a fixed, safe identifier.
    $subdir = trim(str_replace(['\\', "\0"], '/', $subdir), '/');
    if ($subdir === '' || !preg_match('#^[a-z0-9_\-/]+$#i', $subdir)) {
        return null;
    }

    // 5. Keep the prefix filename-safe; it is never taken from user input.
    $prefix = preg_replace('/[^a-z0-9_\-]/i', '', $prefix);
    if (!is_string($prefix) || $prefix === '') {
        $prefix = 'img';
    }

    $relativeDir = 'uploads/' . $subdir . '/';
    $absoluteDir = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativeDir);
    if (!is_dir($absoluteDir) && !@mkdir($absoluteDir, 0755, true) && !is_dir($absoluteDir)) {
        return null;
    }
    if (!is_writable($absoluteDir)) {
        return null;
    }

    // 6. Random, unguessable name with an extension from the MIME allowlist.
    try {
        $random = random_bytes(32);
    } catch (Throwable $e) {
        return null;
    }

    $storedName = $prefix . '_' . hash('sha256', $random) . '.' . $mimeMap[$imageMime];
    $destination = $absoluteDir . $storedName;

    if (!move_uploaded_file($tmpPath, $destination)) {
        return null;
    }

    @chmod($destination, 0644);

    return $relativeDir . $storedName;
}

/**
 * Remove a file previously stored by upload_store_image().
 *
 * The path is constrained to the uploads/ tree and to regular files, so a
 * forged database value cannot be used to unlink arbitrary server files.
 */
function upload_delete_stored_file(string $relativePath): bool
{
    $relativePath = str_replace('\\', '/', trim($relativePath));
    if ($relativePath === '' || strpos($relativePath, "\0") !== false || strpos($relativePath, '..') !== false) {
        return false;
    }

    if (!preg_match('#^uploads/(?:[a-z0-9_\-]+/)*[a-z0-9_\-]+(?:\.[a-z0-9]+)+$#i', $relativePath)) {
        return false;
    }

    $uploadsRoot = realpath(__DIR__ . DIRECTORY_SEPARATOR . 'uploads');
    if ($uploadsRoot === false) {
        return false;
    }

    $target = realpath(__DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath));
    if ($target === false || !is_file($target)) {
        return false;
    }

    $rootPrefix = rtrim($uploadsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if (strncasecmp($target, $rootPrefix, strlen($rootPrefix)) !== 0) {
        return false;
    }

    return @unlink($target);
}
