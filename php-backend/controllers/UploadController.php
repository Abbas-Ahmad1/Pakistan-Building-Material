<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;

class UploadController
{
    private const MAX_BYTES = 5 * 1024 * 1024;
    private const MAX_PIXELS = 40000000; // decompression-bomb guard
    private const MAX_DIMENSION = 12000;

    /** Delegates to the shared core rule (see App\Core\ImageUrl). */
    public static function isValidImageUrl(string $url): bool
    {
        return \App\Core\ImageUrl::isValid($url);
    }

    /**
     * POST /api/upload
     */
    public function upload(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);

        // Check if image URL was sent in JSON
        $imageUrl = $request->stringBody('image_url');
        if ($imageUrl !== null && trim($imageUrl) !== '') {
            $imageUrl = trim($imageUrl);
            if (!self::isValidImageUrl($imageUrl)) {
                Response::error('Image URL must be a valid https URL (or a same-site uploaded image path).', 422);
                return;
            }
            Response::success(['url' => $imageUrl], 'Image URL saved');
            return;
        }

        if (empty($_FILES['image']) || !is_array($_FILES['image'])) {
            Response::error('No image file uploaded.', 422);
            return;
        }
        $file = $_FILES['image'];
        $uploadError = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($uploadError !== UPLOAD_ERR_OK) {
            // Honest status per failure instead of a generic 400:
            // size limits are 413 so the UI can say "too large".
            if (in_array($uploadError, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                Response::error('Image exceeds the maximum upload size of 5MB.', 413);
            } elseif ($uploadError === UPLOAD_ERR_NO_FILE) {
                Response::error('No image file uploaded.', 422);
            } elseif ($uploadError === UPLOAD_ERR_PARTIAL) {
                Response::error('Image upload was interrupted. Please try again.', 422);
            } else {
                error_log("Upload failed with PHP error code {$uploadError}");
                Response::error('Image upload failed on the server. Please try again.', 500);
            }
            return;
        }
        if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            Response::error('No image file uploaded.', 422);
            return;
        }
        if ((int)($file['size'] ?? 0) > self::MAX_BYTES) {
            Response::error('File size exceeds maximum limit of 5MB.', 413);
            return;
        }

        $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = $finfo ? finfo_file($finfo, $file['tmp_name']) : false;
        if ($finfo) {
            finfo_close($finfo);
        }
        // Cross-check with the image header itself: finfo alone can
        // be fooled by polyglot files; dimensions also feed the
        // pixel cap below.
        $imageInfo = @getimagesize($file['tmp_name']);
        if (!in_array($mime, $allowedMimes, true)
            || $imageInfo === false
            || ($imageInfo['mime'] ?? '') !== $mime) {
            Response::error('Invalid file type. Only JPG, PNG, WEBP, and GIF images are allowed.', 422);
            return;
        }
        $width = (int)$imageInfo[0];
        $height = (int)$imageInfo[1];
        if ($width <= 0 || $height <= 0
            || $width > self::MAX_DIMENSION || $height > self::MAX_DIMENSION
            || $width * $height > self::MAX_PIXELS) {
            Response::error('Image dimensions are too large. Please resize it and try again.', 422);
            return;
        }

        $extensionMap = [
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
            'image/gif'  => 'gif',
        ];
        $ext = $extensionMap[$mime] ?? 'jpg';

        // Single source for the on-disk dir and its public URL prefix
        // (config/config.php): files in php-backend/uploads/ are
        // served at /php-backend/uploads/<file> on the cPanel layout.
        $config = require __DIR__ . '/../config/config.php';
        $uploadDir = rtrim((string)($config['upload_dir'] ?? (__DIR__ . '/../uploads')), '/\\') . '/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        $filename = 'prod_' . date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
        $destination = $uploadDir . $filename;

        if (!move_uploaded_file($file['tmp_name'], $destination)) {
            Response::error('Failed to move uploaded file to destination.', 500);
            return;
        }
        @chmod($destination, 0644);

        // Strip EXIF/metadata (phone photos carry GPS coordinates)
        // by re-encoding through GD, applying EXIF orientation
        // first so the picture does not end up sideways.
        $this->stripMetadata($destination, $mime);

        // Opportunistic orphan cleanup: uploads whose product was
        // never saved (or whose image was replaced) otherwise pile
        // up forever. Only our own prod_* files, only when older
        // than 30 days, only when nothing references them.
        $this->cleanupOrphans($uploadDir);

        $publicUrl = rtrim((string)($config['upload_url'] ?? '/php-backend/uploads'), '/') . '/' . $filename;

        Response::success([
            'url'      => $publicUrl,
            'filename' => $filename,
        ], 'Image uploaded successfully');
    }

    private function stripMetadata(string $path, string $mime): void
    {
        if ($mime === 'image/gif') {
            return; // GIF carries no EXIF; re-encoding would kill animation.
        }
        if (!extension_loaded('gd')) {
            error_log('Upload: GD extension unavailable; EXIF metadata not stripped from ' . basename($path));
            return;
        }
        try {
            $image = match ($mime) {
                'image/jpeg' => @imagecreatefromjpeg($path),
                'image/png' => @imagecreatefrompng($path),
                'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
                default => false,
            };
            if ($image === false) {
                error_log('Upload: could not decode image for metadata strip: ' . basename($path));
                return;
            }
            if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
                $exif = @exif_read_data($path);
                $orientation = (int)($exif['Orientation'] ?? 1);
                $image = $this->applyOrientation($image, $orientation);
            }
            if ($mime === 'image/png' || $mime === 'image/webp') {
                imagealphablending($image, false);
                imagesavealpha($image, true);
            }
            $tmp = $path . '.tmp' . bin2hex(random_bytes(4));
            $written = match ($mime) {
                'image/jpeg' => imagejpeg($image, $tmp, 88),
                'image/png' => imagepng($image, $tmp, 6),
                'image/webp' => function_exists('imagewebp') ? imagewebp($image, $tmp, 88) : false,
                default => false,
            };
            imagedestroy($image);
            if ($written && is_file($tmp) && filesize($tmp) > 0) {
                rename($tmp, $path);
                @chmod($path, 0644);
            } elseif (is_file($tmp)) {
                @unlink($tmp);
            }
        } catch (\Throwable $e) {
            error_log('Upload metadata strip failed (original kept): ' . $e->getMessage());
        }
    }

    private function applyOrientation(\GdImage $image, int $orientation): \GdImage
    {
        // Standard EXIF orientation correction (imagerotate is CCW).
        switch ($orientation) {
            case 2:
                imageflip($image, IMG_FLIP_HORIZONTAL);
                break;
            case 3:
                $image = imagerotate($image, 180, 0) ?: $image;
                break;
            case 4:
                imageflip($image, IMG_FLIP_VERTICAL);
                break;
            case 5:
                imageflip($image, IMG_FLIP_HORIZONTAL);
                $image = imagerotate($image, 90, 0) ?: $image;
                break;
            case 6:
                $image = imagerotate($image, -90, 0) ?: $image;
                break;
            case 7:
                imageflip($image, IMG_FLIP_HORIZONTAL);
                $image = imagerotate($image, -90, 0) ?: $image;
                break;
            case 8:
                $image = imagerotate($image, 90, 0) ?: $image;
                break;
        }
        return $image;
    }

    private function cleanupOrphans(string $uploadDir): void
    {
        try {
            $cutoff = time() - 30 * 86400;
            $candidates = [];
            foreach (scandir($uploadDir) ?: [] as $entry) {
                if (!preg_match('/^prod_\d{8}_\d{6}_[0-9a-f]+\.(?:jpg|png|webp|gif)$/', $entry)) {
                    continue;
                }
                $full = $uploadDir . $entry;
                if (is_file($full) && !is_link($full)
                    && ($mtime = filemtime($full)) !== false && $mtime < $cutoff) {
                    $candidates[$entry] = $full;
                }
            }
            if ($candidates === []) {
                return;
            }
            // Referenced basenames from products and settings (logo
            // etc.). Any lookup failure aborts cleanup entirely:
            // never delete on uncertain information.
            $pdo = Database::getConnection();
            $referenced = [];
            $urls = $pdo->query(
                "SELECT image_url FROM products WHERE image_url IS NOT NULL AND image_url <> ''"
            )->fetchAll(\PDO::FETCH_COLUMN);
            $settingValues = $pdo->query(
                "SELECT value FROM settings WHERE value LIKE '%uploads/%'"
            )->fetchAll(\PDO::FETCH_COLUMN);
            foreach (array_merge($urls ?: [], $settingValues ?: []) as $url) {
                $base = basename((string)parse_url((string)$url, PHP_URL_PATH));
                if ($base !== '') {
                    $referenced[$base] = true;
                }
            }
            foreach ($candidates as $entry => $full) {
                if (!isset($referenced[$entry])) {
                    @unlink($full);
                }
            }
        } catch (\Throwable $e) {
            error_log('Upload orphan cleanup skipped: ' . $e->getMessage());
        }
    }
}
