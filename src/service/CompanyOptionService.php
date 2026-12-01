<?php

require_once __DIR__ . '/../common/DBConnection.php';

class CompanyOptionService
{
    const GROUP_TICKET = 'ticket_request_type';
    const GROUP_LEAVE = 'leave_category';
    const GROUP_IZIN = 'izin_keluar_category';

    private $pdo;

    public function __construct(PDO $pdo = null)
    {
        $this->pdo = $pdo ?: DBConnection::pdo();
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public static function groupKeys()
    {
        return array(
            'ticket_request_types' => self::GROUP_TICKET,
            'leave_categories' => self::GROUP_LEAVE,
            'izin_keluar_categories' => self::GROUP_IZIN
        );
    }

    public static function validGroups()
    {
        return array_values(self::groupKeys());
    }

    public static function defaults()
    {
        return array(
            self::GROUP_TICKET => array(
                array('label' => 'Slip Gaji'),
                array('label' => 'Surat Teguran'),
                array('label' => 'Surat Peringatan'),
                array('label' => 'Surat Keterangan Kerja'),
                array('label' => 'Surat Keterangan Aktif Kerja'),
                array('label' => 'Perubahan Data Pribadi'),
                array('label' => 'BPJS & Asuransi'),
                array('label' => 'Reimbursement / Klaim'),
                array('label' => 'Lainnya')
            ),
            self::GROUP_LEAVE => array(
                array('label' => 'Cuti Khusus', 'deducts_quota' => 0),
                array('label' => 'Cuti Tahunan', 'deducts_quota' => 1),
                array('label' => 'Cuti Sakit', 'deducts_quota' => 0),
                array('label' => 'Alpa', 'deducts_quota' => 0),
                array('label' => 'Cuti Unpaid', 'deducts_quota' => 0),
                array('label' => 'Cuti Setengah Hari', 'deducts_quota' => 1, 'is_half_day' => 1)
            ),
            self::GROUP_IZIN => array(
                array('label' => 'Tugas Luar Kantor'),
                array('label' => 'Keperluan Pribadi'),
                array('label' => 'Keperluan Keluarga'),
                array('label' => 'Urusan Kesehatan / Medis'),
                array('label' => 'Lainnya')
            )
        );
    }

    public static function resolveGroup($value)
    {
        $value = trim((string)$value);
        if ($value === '') {
            return '';
        }
        if (in_array($value, self::validGroups(), true)) {
            return $value;
        }
        foreach (self::groupKeys() as $key => $group) {
            if ($value === $key) {
                return $group;
            }
        }
        return '';
    }

    public static function key($label)
    {
        $label = trim((string)$label);
        return function_exists('mb_strtolower') ? mb_strtolower($label) : strtolower($label);
    }

    private static function flag($value)
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        $value = strtolower(trim((string)$value));
        return in_array($value, array('1', 'true', 'yes', 'on'), true) ? 1 : 0;
    }

    public function ensureTable()
    {
        if ($this->pdo->query("SHOW TABLES LIKE 'company_options'")->fetchColumn()) {
            return;
        }
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS company_options (
            id INT(11) NOT NULL AUTO_INCREMENT,
            company_id INT(11) NOT NULL DEFAULT 0,
            option_group VARCHAR(50) NOT NULL,
            label VARCHAR(120) NOT NULL,
            deducts_quota TINYINT(1) NOT NULL DEFAULT 0,
            is_half_day TINYINT(1) NOT NULL DEFAULT 0,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            sort_order INT(11) NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_company_option (company_id, option_group, label),
            KEY idx_company_options_scope (company_id, option_group, is_active)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }

    public function ensureGroup($group, $companyId)
    {
        if (!in_array($group, self::validGroups(), true)) {
            throw new InvalidArgumentException('Grup opsi tidak valid', 422);
        }
        $this->ensureTable();
        $hasActiveColumn = (bool)$this->pdo->query("SHOW COLUMNS FROM company_options LIKE 'is_active'")->fetch();
        if (!$hasActiveColumn) {
            $this->pdo->exec('ALTER TABLE company_options ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1');
        }
        $stmt = $this->pdo->prepare(
            'SELECT id FROM company_options
             WHERE company_id = ? AND option_group = ? AND is_active = 1'
        );
        $stmt->execute(array((int)$companyId, $group));
        $existingIds = array();
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $existingIds[] = (int)$row['id'];
        }
        if (!empty($existingIds)) {
            $this->seedMissingDefaults($group, $companyId);
            return;
        }
        $insert = $this->pdo->prepare(
            'INSERT IGNORE INTO company_options
             (company_id, option_group, label, deducts_quota, is_half_day, is_active, sort_order)
             VALUES (?, ?, ?, ?, ?, 1, ?)'
        );
        foreach (self::defaults()[$group] as $index => $option) {
            $insert->execute(array(
                (int)$companyId,
                $group,
                $option['label'],
                isset($option['deducts_quota']) ? (int)$option['deducts_quota'] : 0,
                isset($option['is_half_day']) ? (int)$option['is_half_day'] : 0,
                $index + 1
            ));
        }
    }

    private function seedMissingDefaults($group, $companyId)
    {
        $existingLabels = array();
        $stmt = $this->pdo->prepare(
            'SELECT label FROM company_options WHERE company_id = ? AND option_group = ?'
        );
        $stmt->execute(array((int)$companyId, $group));
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $existingLabels[self::key($row['label'])] = true;
        }
        $insert = $this->pdo->prepare(
            'INSERT IGNORE INTO company_options
             (company_id, option_group, label, deducts_quota, is_half_day, is_active, sort_order)
             VALUES (?, ?, ?, ?, ?, 1, ?)'
        );
        $sort = (int)$this->pdo->query(
            'SELECT COALESCE(MAX(sort_order), 0) FROM company_options WHERE company_id = ' . (int)$companyId . ' AND option_group = ' . $this->pdo->quote($group)
        )->fetchColumn();
        foreach (self::defaults()[$group] as $index => $option) {
            if (isset($existingLabels[self::key($option['label'])])) {
                continue;
            }
            $sort++;
            $insert->execute(array(
                (int)$companyId,
                $group,
                $option['label'],
                isset($option['deducts_quota']) ? (int)$option['deducts_quota'] : 0,
                isset($option['is_half_day']) ? (int)$option['is_half_day'] : 0,
                $sort
            ));
        }
    }

    public function options($group, $companyId)
    {
        $this->ensureGroup($group, $companyId);
        $stmt = $this->pdo->prepare(
            'SELECT id, company_id, option_group, label, deducts_quota, is_half_day, is_active, sort_order
             FROM company_options
             WHERE company_id = ? AND option_group = ? AND is_active = 1
             ORDER BY sort_order ASC, id ASC'
        );
        $stmt->execute(array((int)$companyId, $group));
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function all($companyId)
    {
        $grouped = array();
        foreach (self::groupKeys() as $key => $group) {
            $grouped[$key] = $this->options($group, $companyId);
        }
        return $grouped;
    }

    public static function map($group, $companyId, PDO $pdo = null, $seed = true)
    {
        if (!in_array($group, self::validGroups(), true)) {
            return array();
        }
        $service = new self($pdo);
        if ($seed) {
            $service->ensureGroup($group, $companyId);
        } else {
            $service->ensureTable();
        }
        $stmt = $service->pdo->prepare(
            'SELECT id, company_id, option_group, label, deducts_quota, is_half_day, is_active, sort_order
             FROM company_options
             WHERE company_id = ? AND option_group = ? AND is_active = 1
             ORDER BY sort_order ASC, id ASC'
        );
        $stmt->execute(array((int)$companyId, $group));
        $map = array();
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[self::key($row['label'])] = $row;
        }
        return $map;
    }

    public static function resolveLabel($group, $value, $companyId, PDO $pdo = null, $seed = true)
    {
        $map = self::map($group, $companyId, $pdo, $seed);
        $key = self::key($value);
        return isset($map[$key]) ? $map[$key]['label'] : null;
    }

    public function add($companyId, $group, $label, $deductsQuota = 0, $isHalfDay = 0)
    {
        if (!in_array($group, self::validGroups(), true)) {
            throw new InvalidArgumentException('Grup opsi tidak valid', 422);
        }
        $label = trim((string)$label);
        if ($label === '') {
            throw new InvalidArgumentException('Label opsi wajib diisi', 422);
        }
        if (function_exists('mb_strlen') ? mb_strlen($label) > 120 : strlen($label) > 120) {
            throw new InvalidArgumentException('Label opsi terlalu panjang', 422);
        }
        $this->ensureGroup($group, $companyId);
        $key = self::key($label);

        $stmt = $this->pdo->prepare(
            'SELECT id, label FROM company_options
             WHERE company_id = ? AND option_group = ? AND is_active = 1'
        );
        $stmt->execute(array((int)$companyId, $group));
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (self::key($row['label']) === $key) {
                throw new InvalidArgumentException('Label opsi sudah digunakan pada grup ini', 422);
            }
        }

        $deducts = self::flag($deductsQuota);
        $halfDay = self::flag($isHalfDay);
        $stmt = $this->pdo->prepare(
            'SELECT id FROM company_options
             WHERE company_id = ? AND option_group = ? AND label = ? LIMIT 1'
        );
        $stmt->execute(array((int)$companyId, $group, $label));
        $existingId = (int)$stmt->fetchColumn();
        if ($existingId > 0) {
            $this->pdo->prepare(
                'UPDATE company_options
                 SET is_active = 1, deducts_quota = ?, is_half_day = ?, sort_order = ?
                 WHERE id = ?'
            )->execute(array($deducts, $halfDay, time(), $existingId));
            $id = $existingId;
        } else {
            $this->pdo->prepare(
                'INSERT INTO company_options
                 (company_id, option_group, label, deducts_quota, is_half_day, is_active, sort_order)
                 VALUES (?, ?, ?, ?, ?, 1, ?)'
            )->execute(array((int)$companyId, $group, $label, $deducts, $halfDay, time()));
            $id = (int)$this->pdo->lastInsertId();
        }

        $stmt = $this->pdo->prepare('SELECT * FROM company_options WHERE id = ? LIMIT 1');
        $stmt->execute(array($id));
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function delete($companyId, $group, $id = 0, $label = '')
    {
        $this->ensureTable();
        $row = null;
        if ((int)$id > 0) {
            $sql = 'SELECT * FROM company_options
                    WHERE id = ? AND company_id = ? AND is_active = 1';
            $params = array((int)$id, (int)$companyId);
            if ($group !== '') {
                $sql .= ' AND option_group = ?';
                $params[] = $group;
            }
            $stmt = $this->pdo->prepare($sql . ' LIMIT 1');
            $stmt->execute($params);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } elseif (trim((string)$label) !== '' && $group !== '') {
            $stmt = $this->pdo->prepare(
                'SELECT * FROM company_options
                 WHERE company_id = ? AND option_group = ? AND is_active = 1'
            );
            $stmt->execute(array((int)$companyId, $group));
            $key = self::key($label);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $candidate) {
                if (self::key($candidate['label']) === $key) {
                    $row = $candidate;
                    break;
                }
            }
        } else {
            throw new InvalidArgumentException('id atau option_group + label wajib diisi', 422);
        }

        if (!$row) {
            throw new InvalidArgumentException('Opsi tidak ditemukan', 404);
        }
        $group = $row['option_group'];
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM company_options
             WHERE company_id = ? AND option_group = ? AND is_active = 1'
        );
        $stmt->execute(array((int)$companyId, $group));
        if ((int)$stmt->fetchColumn() <= 1) {
            throw new InvalidArgumentException('Grup harus memiliki minimal satu opsi aktif', 422);
        }
        $this->pdo->prepare('UPDATE company_options SET is_active = 0 WHERE id = ?')
            ->execute(array((int)$row['id']));
        return $row;
    }
}
