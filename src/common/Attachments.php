<?php

require_once __DIR__ . '/DBConnection.php';
require_once __DIR__ . '/../helper/UploadStorage.php';

class HrisAttachments
{
    const TABLE = 'hris_entity_attachments';
    private static $tableReady = false;

    public static function ensureTable(PDO $pdo)
    {
        if (self::$tableReady) {
            return;
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            entity_type VARCHAR(40) NOT NULL,
            entity_id INT NOT NULL,
            file_name VARCHAR(255) NOT NULL,
            file_path VARCHAR(500) NOT NULL,
            file_mime VARCHAR(120) NULL,
            created_at DATETIME NULL,
            KEY idx_hris_entity_attachment (entity_type, entity_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        self::$tableReady = true;
    }

    private static function appendOne(array &$out, array &$seen, array $file)
    {
        $error = (int)(isset($file['error']) ? $file['error'] : UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_NO_FILE) {
            return;
        }
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new InvalidArgumentException('Ukuran file melebihi batas server (maksimal ' . ini_get('upload_max_filesize') . ')', 422);
        }
        if ($error !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('Gagal mengunggah lampiran', 422);
        }
        $tmp = isset($file['tmp_name']) ? (string)$file['tmp_name'] : '';
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            throw new InvalidArgumentException('Lampiran tidak valid', 422);
        }
        $name = isset($file['name']) ? basename((string)$file['name']) : 'lampiran';
        $contentHash = @md5_file($tmp);
        $key = ($contentHash !== false ? $contentHash : md5($tmp)) . '|' . $name;
        if (isset($seen[$key])) {
            return;
        }
        $seen[$key] = true;
        $out[] = array(
            'name' => $name,
            'tmp' => $tmp,
            'type' => isset($file['type']) ? (string)$file['type'] : '',
        );
    }

    public static function collect(
        array $fieldNames = array('file', 'attachment', 'lampiran', 'dokumen', 'photo', 'image', 'attachments', 'files')
    ) {
        $out = array();
        $seen = array();
        foreach ($fieldNames as $key) {
            if (!isset($_FILES[$key]) || !is_array($_FILES[$key])) {
                continue;
            }
            $file = $_FILES[$key];
            if (isset($file['name']) && is_array($file['name'])) {
                $count = count($file['name']);
                for ($i = 0; $i < $count; $i++) {
                    self::appendOne($out, $seen, array(
                        'name' => isset($file['name'][$i]) ? $file['name'][$i] : '',
                        'type' => isset($file['type'][$i]) ? $file['type'][$i] : '',
                        'tmp_name' => isset($file['tmp_name'][$i]) ? $file['tmp_name'][$i] : '',
                        'error' => isset($file['error'][$i]) ? $file['error'][$i] : UPLOAD_ERR_NO_FILE,
                    ));
                }
            } else {
                self::appendOne($out, $seen, $file);
            }
        }
        return $out;
    }

    public static function replace(PDO $pdo, $entityType, $entityId, array $files)
    {
        try {
            self::ensureTable($pdo);
            $delete = $pdo->prepare('DELETE FROM ' . self::TABLE . ' WHERE entity_type = ? AND entity_id = ?');
            $delete->execute(array((string)$entityType, (int)$entityId));
        } catch (Throwable $e) {
            error_log('HrisAttachments replace: ' . $e->getMessage());
            return false;
        }
        return self::save($pdo, $entityType, $entityId, $files);
    }

    public static function save(PDO $pdo, $entityType, $entityId, array $files)
    {
        if (!$files) {
            return true;
        }
        try {
            self::ensureTable($pdo);
            $stmt = $pdo->prepare(
                'INSERT INTO ' . self::TABLE . '
                 (entity_type, entity_id, file_name, file_path, file_mime, created_at)
                 VALUES (?, ?, ?, ?, ?, NOW())'
            );
            foreach ($files as $file) {
                $stmt->execute(array(
                    (string)$entityType,
                    (int)$entityId,
                    mb_substr((string)(isset($file['name']) ? $file['name'] : 'lampiran'), 0, 255),
                    mb_substr((string)(isset($file['path']) ? $file['path'] : ''), 0, 500),
                    isset($file['mime']) ? mb_substr((string)$file['mime'], 0, 120) : null,
                ));
            }
            return true;
        } catch (Throwable $e) {
            error_log('HrisAttachments save: ' . $e->getMessage());
            return false;
        }
    }

    public static function fetch(PDO $pdo, $entityType, $entityId, $urlPrefix = '../../')
    {
        if ((int)$entityId <= 0) {
            return array();
        }
        try {
            self::ensureTable($pdo);
            $stmt = $pdo->prepare(
                'SELECT id, file_name, file_path, file_mime FROM ' . self::TABLE . '
                 WHERE entity_type = ? AND entity_id = ? ORDER BY id ASC'
            );
            $stmt->execute(array((string)$entityType, (int)$entityId));
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            error_log('HrisAttachments fetch: ' . $e->getMessage());
            return array();
        }
        $out = array();
        foreach ($rows as $row) {
            $path = (string)$row['file_path'];
            $isDataUrl = strpos($path, 'data:') === 0;
            $publicUrl = $isDataUrl ? $path : UploadStorage::publicUrl($path);
            if ($publicUrl === null) {
                continue;
            }
            $out[] = array(
                'id' => (int)$row['id'],
                'namaFile' => (string)$row['file_name'],
                'name' => (string)$row['file_name'],
                'file_name' => (string)$row['file_name'],
                'url' => $publicUrl,
                'file_url' => $publicUrl,
                'path' => $isDataUrl ? '' : $path,
                'file_path' => $isDataUrl ? '' : $path,
                'mime' => (string)$row['file_mime'],
                'file_mime' => (string)$row['file_mime'],
            );
        }
        return $out;
    }
}
