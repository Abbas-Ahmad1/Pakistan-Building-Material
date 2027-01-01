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

        // SEC-05 fail-closed: re-encode to a TEMP file first (strips
        // EXIF/GPS and any embedded metadata, applying EXIF
        // orientation so the picture does not end up sideways).
        // The original upload is never stored: if re-encoding fails
        // for any reason (GD missing, decode/encode failure, output
        // not a valid image of the same type) the upload is refused
        // instead of keeping a file that may carry GPS coordinates.
        $tmpDestination = $uploadDir . '.tmp_' . bin2hex(random_bytes(8)) . '.' . $ext;
        if (!self::stripMetadata($file['tmp_name'], $tmpDestination, $mime)) {
            if (is_file($tmpDestination)) {
                @unlink($tmpDestination);
            }
            Response::error('Image could not be processed safely on the server. Please try a different image.', 422);
            return;
        }
        if (!rename($tmpDestination, $destination)) {
            @unlink($tmpDestination);
            Response::error('Failed to move uploaded file to destination.', 500);
            return;
        }
        @chmod($destination, 0644);

        // BE-05: audit the upload; if the audit row cannot be
        // written the file is removed again, so no unaudited upload
        // is left behind (logAudit rethrows inside a transaction).
        Database::beginTransaction();
        try {
            Auth::logAudit(
                $session['userId'], 'UPLOAD_IMAGE', 'Uploads', null,
                "Uploaded product image {$filename} ({$mime}, {$width}x{$height})",
                $request->getClientIp()
            );
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            @unlink($destination);
            error_log('Upload audit failed, file removed: ' . $e->getMessage());
            Response::error('Image upload failed on the server. Please try again.', 500);
            return;
        }

        // Opportunistic orphan cleanup: uploads whose product was
        // never saved (or whose image was replaced) otherwise pile
        // up forever. Only our own prod_* files, only when older
        // than 30 days, only when nothing references them.
        $this->cleanupOrphans($uploadDir);
        // D-16: a request that died mid-strip (timeout, fatal, host
        // kill) leaves its .tmp_* re-encode behind; the prod_* orphan
        // pass above never matches those names, so they piled up
        // forever. Sweep stale temp files in the upload dir and the
        // private proofs subdir (same .tmp_ naming) too.
        $this->cleanupTmpOrphans($uploadDir);
        $this->cleanupTmpOrphans($uploadDir . 'proofs/');

        $publicUrl = rtrim((string)($config['upload_url'] ?? '/php-backend/uploads'), '/') . '/' . $filename;

        Response::success([
            'url'      => $publicUrl,
            'filename' => $filename,
        ], 'Image uploaded successfully');
    }

    /**
     * Re-encode $source to $destination through GD, dropping all
     * metadata. Returns false on ANY failure (caller refuses the
     * upload; the original is never kept). GIF is re-encoded too:
     * GIF comment/application extensions can carry metadata, so the
     * fail-closed price is that an animated GIF becomes a static
     * first frame. WebP needs GD WebP support; without it the
     * upload is refused rather than stored unstripped.
     * Public static so the Hawala proof-picture upload
     * (migration 047) reuses the exact same fail-closed strip.
     */
    public static function stripMetadata(string $source, string $destination, string $mime): bool
    {
        if (!extension_loaded('gd')) {
            error_log('Upload refused: GD extension unavailable, metadata cannot be stripped.');
            return false;
        }
        $image = null;
        try {
            $image = match ($mime) {
                'image/jpeg' => @imagecreatefromjpeg($source),
                'image/png' => @imagecreatefrompng($source),
                'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($source) : false,
                'image/gif' => @imagecreatefromgif($source),
                default => false,
            };
            if ($image === false) {
                error_log('Upload refused: could not decode image for metadata strip.');
                return false;
            }
            if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
                $exif = @exif_read_data($source);
                $orientation = (int)($exif['Orientation'] ?? 1);
                $image = self::applyOrientation($image, $orientation);
            }
            if ($mime === 'image/png' || $mime === 'image/webp' || $mime === 'image/gif') {
                imagealphablending($image, false);
                imagesavealpha($image, true);
            }
            $written = match ($mime) {
                'image/jpeg' => imagejpeg($image, $destination, 88),
                'image/png' => imagepng($image, $destination, 6),
                'image/webp' => function_exists('imagewebp') ? imagewebp($image, $destination, 88) : false,
                'image/gif' => imagegif($image, $destination),
                default => false,
            };
            imagedestroy($image);
            $image = null;
            if (!$written || !is_file($destination) || filesize($destination) === 0) {
                @unlink($destination);
                return false;
            }
            // D-16: the 5MB cap was checked on the ORIGINAL upload,
            // but re-encoding can grow a file past it (e.g. a small
            // highly-compressed PNG re-encoded at GD quality). The
            // stored file must obey the same cap, so recheck the
            // re-encoded size and refuse (deleting the temp output)
            // instead of storing an over-limit file.
            if (filesize($destination) > self::MAX_BYTES) {
                error_log('Upload refused: re-encoded image exceeds the 5MB limit.');
                @unlink($destination);
                return false;
            }
            // The re-encoded output must itself be a valid image of
            // the same type before it may be stored.
            $outInfo = @getimagesize($destination);
            if ($outInfo === false || ($outInfo['mime'] ?? '') !== $mime) {
                @unlink($destination);
                return false;
            }
            // D-01: the re-encoded file starts private (0600).
            // Product uploads are chmodded 0644 by upload() after
            // the rename because they are public storefront
            // images; Hawala proof pictures stay 0600.
            @chmod($destination, 0600);
            return true;
        } catch (\Throwable $e) {
            if ($image instanceof \GdImage) {
                imagedestroy($image);
            }
            error_log('Upload refused: metadata strip failed: ' . $e->getMessage());
            return false;
        }
    }

    private static function applyOrientation(\GdImage $image, int $orientation): \GdImage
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

    // L-15: orphan cleanup is opportunistic housekeeping on the
    // upload request, so its work is bounded per run: at most
    // this many directory entries examined, this many orphan
    // candidates collected, and this many files deleted. A large
    // backlog drains over subsequent uploads instead of making
    // one upload scan/delete the whole directory.
    private const ORPHAN_SCAN_LIMIT = 1000;
    private const ORPHAN_CANDIDATE_LIMIT = 200;
    private const ORPHAN_DELETE_LIMIT = 50;

    /**
     * D-16: delete stale .tmp_* re-encode leftovers (older than a
     * day, so an in-flight upload is never touched). Bounded like
     * the prod_* orphan pass; only our exact temp naming, never a
     * symlink, and any failure just skips cleanup.
     */
    private function cleanupTmpOrphans(string $dir): void
    {
        try {
            if (!is_dir($dir)) {
                return;
            }
            $cutoff = time() - 86400;
            $handle = @opendir($dir);
            if ($handle === false) {
                return;
            }
            $examined = 0;
            $deleted = 0;
            while (($entry = readdir($handle)) !== false) {
                if (++$examined > self::ORPHAN_SCAN_LIMIT
                    || $deleted >= self::ORPHAN_DELETE_LIMIT) {
                    break;
                }
                if (!preg_match('/^\.tmp_[0-9a-f]+\.(?:jpg|png|webp|gif)$/', $entry)) {
                    continue;
                }
                $full = $dir . $entry;
                if (is_file($full) && !is_link($full)
                    && ($mtime = filemtime($full)) !== false && $mtime < $cutoff
                    && @unlink($full)) {
                    $deleted++;
                }
            }
            closedir($handle);
        } catch (\Throwable $e) {
            error_log('Upload tmp cleanup skipped: ' . $e->getMessage());
        }
    }

    private function cleanupOrphans(string $uploadDir): void
    {
        try {
            $cutoff = time() - 30 * 86400;
            $candidates = [];
            $handle = @opendir($uploadDir);
            if ($handle === false) {
                return;
            }
            $examined = 0;
            while (($entry = readdir($handle)) !== false) {
                if (++$examined > self::ORPHAN_SCAN_LIMIT
                    || count($candidates) >= self::ORPHAN_CANDIDATE_LIMIT) {
                    break;
                }
                if (!preg_match('/^prod_\d{8}_\d{6}_[0-9a-f]+\.(?:jpg|png|webp|gif)$/', $entry)) {
                    continue;
                }
                $full = $uploadDir . $entry;
                if (is_file($full) && !is_link($full)
                    && ($mtime = filemtime($full)) !== false && $mtime < $cutoff) {
                    $candidates[$entry] = $full;
                }
            }
            closedir($handle);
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
            $deleted = 0;
            foreach ($candidates as $entry => $full) {
                if ($deleted >= self::ORPHAN_DELETE_LIMIT) {
                    break;
                }
                if (!isset($referenced[$entry]) && @unlink($full)) {
                    $deleted++;
                }
            }
        } catch (\Throwable $e) {
            error_log('Upload orphan cleanup skipped: ' . $e->getMessage());
        }
    }
}
