<?php
// =======================================================
// File Upload & Secure Download Controller
// =======================================================

class FileController {
    public static function uploadTitleImage(PDO $pdo): void {
        Auth::requireAuth($pdo);

        if (empty($_FILES['file'])) {
            Response::error("No image file provided in request.", 400);
        }

        $uploadErr = $_FILES['file']['error'];
        if ($uploadErr !== UPLOAD_ERR_OK) {
            Response::error("Image upload error code: $uploadErr", 400);
        }

        $file = $_FILES['file'];
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $allowed = ['png', 'jpg', 'jpeg', 'webp', 'gif'];

        if (!in_array($ext, $allowed, true)) {
            Response::error("Invalid image format. Allowed: PNG, JPG, JPEG, WEBP, GIF", 422);
        }

        $config = require dirname(__DIR__, 2) . '/config/config.php';
        $targetDir = $config['storage']['images'];

        if (!is_dir($targetDir)) {
            @mkdir($targetDir, 0777, true);
        }
        @chmod($targetDir, 0777);

        $filename = sprintf("img_%s_%s.%s", time(), bin2hex(random_bytes(4)), $ext);
        $targetPath = $targetDir . '/' . $filename;

        if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
            Response::error("Failed to save image to server storage.", 500);
        }

        // Return relative URL that the frontend resolves against API base
        $publicUrl = '/api/files/view-image/' . $filename;

        Response::json([
            'message' => 'Image uploaded successfully.',
            'url'     => $publicUrl,
        ]);
    }

    public static function viewImage(string $filename): void {
        $config = require dirname(__DIR__, 2) . '/config/config.php';
        $safeName = basename($filename);
        $filePath = $config['storage']['images'] . '/' . $safeName;

        if (!file_exists($filePath)) {
            Response::notFound("Image file not found.");
        }

        $ext = strtolower(pathinfo($safeName, PATHINFO_EXTENSION));
        $mime = match ($ext) {
            'png'  => 'image/png',
            'webp' => 'image/webp',
            'gif'  => 'image/gif',
            default=> 'image/jpeg',
        };

        Response::handleCors();
        header("Content-Type: $mime");
        header("Content-Length: " . filesize($filePath));
        header("Cache-Control: public, max-age=86400");
        readfile($filePath);
        exit();
    }

    public static function downloadFile(PDO $pdo, int $fileId): void {
        Auth::requireAuth($pdo);

        $stmt = $pdo->prepare("SELECT * FROM project_files WHERE id = ?");
        $stmt->execute([$fileId]);
        $file = $stmt->fetch();

        if (!$file) {
            Response::notFound("File record not found in system.");
        }

        $filePath = $file['storage_path'];
        if (!file_exists($filePath)) {
            Response::notFound("File not found on server storage.");
        }

        Response::handleCors();
        $filename = basename($file['original_filename']);
        header('Content-Description: File Transfer');
        header('Content-Type: ' . ($file['mime_type'] ?: 'application/octet-stream'));
        header('Content-Disposition: attachment; filename="' . addslashes($filename) . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
        header('Expires: 0');
        header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
        header('Pragma: public');
        header('Content-Length: ' . filesize($filePath));

        if (ob_get_level()) {
            @ob_end_clean();
        }
        readfile($filePath);
        exit();
    }
}
