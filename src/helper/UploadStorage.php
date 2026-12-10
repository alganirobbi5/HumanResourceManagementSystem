<?php

class UploadStorage
{
    /** Folder fisik semua lampiran pengguna. Tidak boleh masuk repository. */
    const STORAGE_ROOT = 'storage';

    /** Folder lama yang tetap dibaca untuk kompatibilitas data existing. */
    const LEGACY_ROOT = 'uploads';

    private static $featureDirs = array(
        'pengumuman' => 'storage/pengumuman',
        'announcement' => 'storage/pengumuman',
        'announcements' => 'storage/pengumuman',
        'notice' => 'storage/pengumuman',
        'notices' => 'storage/pengumuman',

        'absensi' => 'storage/absensi',
        'attendance' => 'storage/absensi',
        'selfie' => 'storage/absensi',

        'room_chat' => 'storage/room_chat',
        'chat' => 'storage/room_chat',

        'cuti' => 'storage/cuti',
        'leave' => 'storage/cuti',

        'izin_keluar' => 'storage/izin_keluar',
        'izin' => 'storage/izin_keluar',

        'medical_claims' => 'storage/medical_claim',
        'medical_claim' => 'storage/medical_claim',
        'klaim_medis' => 'storage/medical_claim',

        'performance' => 'storage/performance',
        'performance_management' => 'storage/performance',

        'tiket_hr' => 'storage/tiket_hr',
        'hr_ticket' => 'storage/tiket_hr',
        'hr_tickets' => 'storage/tiket_hr',

        'peraturan_perusahaan' => 'storage/peraturan_perusahaan',
        'company_regulations' => 'storage/peraturan_perusahaan',
        'regulations' => 'storage/peraturan_perusahaan',

        'slip_gaji' => 'storage/slip_gaji',
        'pay_slip' => 'storage/slip_gaji',
        'pay_slips' => 'storage/slip_gaji',

        'profil' => 'storage/profil',
        'profile' => 'storage/profil',
        'avatar' => 'storage/profil',

        'perusahaan' => 'storage/perusahaan',
        'company' => 'storage/perusahaan',
    );

    public static function baseDir()
    {
        return realpath(__DIR__ . '/../../') ?: (__DIR__ . '/../..');
    }

    public static function featureDir($feature)
    {
        $feature = self::sanitizeFeature($feature);
        $relative = isset(self::$featureDirs[$feature])
            ? self::$featureDirs[$feature]
            : (self::STORAGE_ROOT . '/' . $feature);
        self::ensureDir($relative);
        return $relative;
    }

    public static function ensureFeatureDirs()
    {
        $dirs = array_values(array_unique(array_values(self::$featureDirs)));
        sort($dirs);
        foreach ($dirs as $dir) {
            self::ensureDir($dir);
        }
        return $dirs;
    }

    private static function sanitizeFeature($feature)
    {
        $feature = strtolower(trim((string)$feature));
        $feature = preg_replace('/[^a-z0-9_-]/', '_', $feature);
        $feature = trim($feature, '_');
        return $feature !== '' ? $feature : 'misc';
    }

    public static function ensureDir($relativeDir)
    {
        $relativeDir = trim(str_replace('\\', '/', (string)$relativeDir), '/');
        $abs = self::baseDir() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativeDir);
        if (!is_dir($abs) && !@mkdir($abs, 0775, true) && !is_dir($abs)) {
            // Sebagian server hanya mengizinkan mode yang lebih longgar.
            @mkdir($abs, 0777, true);
        }
        if (!is_dir($abs)) {
            throw new RuntimeException('Gagal membuat folder upload: ' . $relativeDir, 500);
        }
        @chmod($abs, 0775);
        $index = $abs . DIRECTORY_SEPARATOR . 'index.html';
        if (!is_file($index)) {
            @file_put_contents($index, "<!DOCTYPE html><title></title>\n");
        }
        return $abs;
    }

    public static function cleanFileName($name)
    {
        $name = basename((string)$name);
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '_', $name);
        $name = str_replace(array('/', '\\', chr(0)), '_', $name);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $ext = preg_replace('/[^a-z0-9]/', '', $ext);
        $base = pathinfo($name, PATHINFO_FILENAME);
        $base = preg_replace('/[^A-Za-z0-9._-]/', '_', $base);
        $base = trim($base, '._-');
        if ($base === '') {
            $base = 'file';
        }
        $base = substr($base, 0, 120);
        return $ext !== '' ? ($base . '.' . $ext) : $base;
    }

    public static function uniqueName($originalName)
    {
        $clean = self::cleanFileName($originalName);
        $ext = strtolower(pathinfo($clean, PATHINFO_EXTENSION));
        $base = pathinfo($clean, PATHINFO_FILENAME);
        $prefix = date('Ymd_His') . '_' . bin2hex(random_bytes(4));
        return $ext !== '' ? ($prefix . '_' . $base . '.' . $ext) : ($prefix . '_' . $base);
    }

    private static function appBaseUrl()
    {
        $host = isset($_SERVER['HTTP_HOST']) ? trim((string)$_SERVER['HTTP_HOST']) : '';
        if ($host !== '') {
            $https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
                || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');
            $scheme = $https ? 'https' : 'http';
            $script = isset($_SERVER['SCRIPT_NAME']) ? str_replace('\\', '/', (string)$_SERVER['SCRIPT_NAME']) : '';
            $pos = strpos($script, '/src/api/');
            $prefix = $pos !== false ? substr($script, 0, $pos) : '/HRM';
            $prefix = '/' . ltrim((string)$prefix, '/');
            return $scheme . '://' . $host . rtrim($prefix, '/');
        }
        return 'https://hris.deswaintegragroup.id/HRM';
    }

    /**
     * Ambil bagian path mulai dari folder lampiran terkelola
     * (`uploads/` lama atau `storage/` baru), tanpa prefix host/absolut.
     */
    public static function managedRelativePath($path)
    {
        $path = str_replace('\\', '/', (string)$path);
        $best = false;
        foreach (array(self::LEGACY_ROOT . '/', self::STORAGE_ROOT . '/') as $root) {
            $pos = strpos($path, $root);
            while ($pos !== false && $pos > 0 && $path[$pos - 1] !== '/') {
                $pos = strpos($path, $root, $pos + 1);
            }
            if ($pos !== false && ($best === false || $pos < $best)) {
                $best = $pos;
            }
        }
        return $best === false ? ltrim($path, '/') : substr($path, $best);
    }

    public static function normalizeAttachmentUrl($path)
    {
        $path = trim(str_replace('\\', '/', (string)$path));
        if ($path === '' || strpos($path, 'data:') === 0) {
            return null;
        }
        if (preg_match('/^https?:\/\//i', $path)) {
            $path = preg_replace('#^https?://[^/]+(?::\d+)?/HRM/#i', self::appBaseUrl() . '/', $path);
            return $path;
        }
        $path = preg_replace('#^/var/www/html/HRM/?#i', '', $path);
        $path = preg_replace('#^[A-Za-z]:/laragon/www/HumanResourceManagementSystem/?#i', '', $path);
        $path = self::managedRelativePath(ltrim($path, '/'));
        if ($path === '') {
            return null;
        }
        return self::appBaseUrl() . '/' . ltrim($path, '/');
    }

    public static function publicUrl($path)
    {
        $normalized = self::normalizeAttachmentUrl($path);
        if ($normalized !== null) {
            return $normalized;
        }
        $path = trim(str_replace('\\', '/', (string)$path));
        if ($path === '' || strpos($path, 'data:') === 0) {
            return null;
        }
        if (preg_match('/^https?:\/\//i', $path)) {
            return $path;
        }
        $path = ltrim($path, '/');
        return self::appBaseUrl() . '/' . $path;
    }

    public static function storeUploadedFile(array $file, $feature, $maxBytes = 52428800)
    {
        $err = (int)(isset($file['error']) ? $file['error'] : UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            throw new InvalidArgumentException('Ukuran file melebihi batas server', 422);
        }
        if ($err !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('Gagal mengunggah file', 422);
        }
        $tmp = isset($file['tmp_name']) ? (string)$file['tmp_name'] : '';
        $original = isset($file['name']) ? basename((string)$file['name']) : '';
        if ($tmp === '' || $original === '' || !is_uploaded_file($tmp)) {
            throw new InvalidArgumentException('File upload tidak valid', 422);
        }
        $size = isset($file['size']) ? (int)$file['size'] : @filesize($tmp);
        if ($size !== false && $size > $maxBytes) {
            throw new InvalidArgumentException('Ukuran file terlalu besar', 422);
        }
        try {
            $relativeDir = self::featureDir($feature);
            return self::moveUploadTo($tmp, $original, $relativeDir, $size, isset($file['type']) ? (string)$file['type'] : '');
        } catch (RuntimeException $e) {
            error_log('UploadStorage fallback: ' . $e->getMessage());
            $relativeDir = self::LEGACY_ROOT . '/' . self::sanitizeFeature($feature);
            return self::moveUploadTo($tmp, $original, $relativeDir, $size, isset($file['type']) ? (string)$file['type'] : '');
        }
    }

    private static function moveUploadTo($tmp, $original, $relativeDir, $size, $mimeHint)
    {
        $absDir = self::ensureDir($relativeDir);
        $storedName = self::uniqueName($original);
        $dest = $absDir . DIRECTORY_SEPARATOR . $storedName;
        if (!@move_uploaded_file($tmp, $dest)) {
            $bytes = @file_get_contents($tmp);
            if ($bytes === false || @file_put_contents($dest, $bytes) === false) {
                throw new RuntimeException('Gagal menyimpan file upload', 500);
            }
        }
        @chmod($dest, 0644);
        $mime = trim((string)$mimeHint);
        if ($mime === '' || strpos($mime, '/') === false) {
            $mime = function_exists('mime_content_type') ? (string)@mime_content_type($dest) : '';
        }
        if ($mime === '') {
            $mime = 'application/octet-stream';
        }
        $relativePath = $relativeDir . '/' . $storedName;
        return array(
            'name' => $original,
            'file_name' => $original,
            'stored_name' => $storedName,
            'path' => $relativePath,
            'file_path' => $relativePath,
            'relative_path' => $relativePath,
            'url' => self::publicUrl($relativePath),
            'file_url' => self::publicUrl($relativePath),
            'mime' => $mime,
            'file_mime' => $mime,
            'size' => is_file($dest) ? (int)@filesize($dest) : $size,
        );
    }

    public static function storeBytes($original, $bytes, $feature, $mimeHint = '', $maxBytes = 52428800)
    {
        $original = basename((string)$original);
        $bytes = (string)$bytes;
        if ($original === '' || $bytes === '') {
            throw new InvalidArgumentException('File tidak valid', 422);
        }
        if (strlen($bytes) > $maxBytes) {
            throw new InvalidArgumentException('Ukuran file terlalu besar', 422);
        }
        try {
            $relativeDir = self::featureDir($feature);
            return self::writeBytesTo($original, $bytes, $relativeDir, $mimeHint);
        } catch (RuntimeException $e) {
            // Folder storage tidak dapat ditulis (izin server): pakai folder
            // uploads lama yang tetap dibaca aplikasi.
            error_log('UploadStorage fallback: ' . $e->getMessage());
            $relativeDir = self::LEGACY_ROOT . '/' . self::sanitizeFeature($feature);
            return self::writeBytesTo($original, $bytes, $relativeDir, $mimeHint);
        }
    }

    private static function writeBytesTo($original, $bytes, $relativeDir, $mimeHint)
    {
        $absDir = self::ensureDir($relativeDir);
        $storedName = self::uniqueName($original);
        $dest = $absDir . DIRECTORY_SEPARATOR . $storedName;
        if (@file_put_contents($dest, $bytes) === false) {
            throw new RuntimeException('Gagal menyimpan file upload', 500);
        }
        @chmod($dest, 0644);
        $mime = trim((string)$mimeHint);
        if ($mime === '' || strpos($mime, '/') === false) {
            $mime = function_exists('mime_content_type') ? (string)@mime_content_type($dest) : '';
        }
        if ($mime === '') {
            $mime = 'application/octet-stream';
        }
        $relativePath = $relativeDir . '/' . $storedName;
        return array(
            'name' => $original,
            'file_name' => $original,
            'stored_name' => $storedName,
            'path' => $relativePath,
            'file_path' => $relativePath,
            'relative_path' => $relativePath,
            'url' => self::publicUrl($relativePath),
            'file_url' => self::publicUrl($relativePath),
            'mime' => $mime,
            'file_mime' => $mime,
            'size' => strlen($bytes),
        );
    }

    public static function normalizeFiles($key)
    {
        if (!isset($_FILES[$key]) || !is_array($_FILES[$key])) {
            return array();
        }
        $file = $_FILES[$key];
        if (isset($file['name']) && is_array($file['name'])) {
            $out = array();
            $count = count($file['name']);
            for ($i = 0; $i < $count; $i++) {
                $out[] = array(
                    'name' => isset($file['name'][$i]) ? $file['name'][$i] : '',
                    'type' => isset($file['type'][$i]) ? $file['type'][$i] : '',
                    'tmp_name' => isset($file['tmp_name'][$i]) ? $file['tmp_name'][$i] : '',
                    'error' => isset($file['error'][$i]) ? $file['error'][$i] : UPLOAD_ERR_NO_FILE,
                    'size' => isset($file['size'][$i]) ? $file['size'][$i] : 0,
                );
            }
            return $out;
        }
        return array($file);
    }

    public static function resolvePath($storedPath)
    {
        $path = trim(str_replace('\\', '/', (string)$storedPath));
        if ($path === '') {
            return null;
        }
        $path = ltrim($path, '/');
        $base = realpath(self::baseDir());

        foreach (self::candidatePaths($path) as $candidate) {
            $abs = realpath(self::baseDir() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $candidate));
            if ($abs !== false && $base !== false && strpos($abs, $base . DIRECTORY_SEPARATOR) === 0 && is_file($abs)) {
                return $abs;
            }
        }

        // Backward compat: selfie lama yang tersimpan langsung di storage/selfies.
        $oldBase = realpath(self::baseDir() . DIRECTORY_SEPARATOR . self::STORAGE_ROOT . DIRECTORY_SEPARATOR . 'selfies');
        $oldAbs = realpath(self::baseDir() . DIRECTORY_SEPARATOR . self::STORAGE_ROOT . DIRECTORY_SEPARATOR . 'selfies' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path));
        if ($oldAbs !== false && $oldBase !== false && strpos($oldAbs, $oldBase . DIRECTORY_SEPARATOR) === 0 && is_file($oldAbs)) {
            return $oldAbs;
        }

        return null;
    }

    /** Kandidat path: path asli, versi storage baru, dan versi uploads lama. */
    private static function candidatePaths($path)
    {
        $candidates = array($path);
        foreach (self::legacyAliases() as $storagePrefix => $legacyPrefixes) {
            foreach ($legacyPrefixes as $legacyPrefix) {
                if (strpos($path, $storagePrefix . '/') === 0) {
                    $candidates[] = $legacyPrefix . substr($path, strlen($storagePrefix));
                }
                if (strpos($path, $legacyPrefix . '/') === 0) {
                    $candidates[] = $storagePrefix . substr($path, strlen($legacyPrefix));
                }
            }
        }
        return array_values(array_unique($candidates));
    }

    /** Pemetaan folder storage baru ke folder uploads lama. */
    private static function legacyAliases()
    {
        return array(
            'storage/pengumuman' => array('uploads/pengumuman'),
            'storage/absensi' => array('uploads/absensi'),
            'storage/room_chat' => array('uploads/room_chat'),
            'storage/cuti' => array('uploads/cuti'),
            'storage/izin_keluar' => array('uploads/izin_keluar'),
            'storage/medical_claim' => array('uploads/medical_claims', 'uploads/medical_claim'),
            'storage/performance' => array('uploads/performance'),
            'storage/tiket_hr' => array('uploads/tiket_hr'),
            'storage/peraturan_perusahaan' => array('uploads/peraturan_perusahaan', 'uploads/regulations'),
            'storage/slip_gaji' => array('uploads/slip_gaji', 'uploads/pay_slip'),
            'storage/profil' => array('uploads/profil'),
            'storage/perusahaan' => array('uploads/perusahaan'),
        );
    }
}
