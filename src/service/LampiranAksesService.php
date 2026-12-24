<?php

require_once __DIR__ . '/../common/DBConnection.php';
require_once __DIR__ . '/../common/Auth.php';
require_once __DIR__ . '/LeaveLeaderService.php';

/**
 * Menentukan siapa yang boleh membuka file lampiran.
 *
 * Pemilik file dicari dari data fiturnya (slip gaji, klaim, tiket, dan
 * seterusnya) lalu dicocokkan dengan aturan akses fitur tersebut. File yang
 * tidak tercatat di data mana pun ditolak.
 */
class LampiranAksesService
{
    /** Umur tautan sementara (detik); cukup untuk memutar video panjang. */
    const UMUR_TAUTAN = 900;

    private $pdo;
    private $kolom = array();

    public function __construct(PDO $pdo = null)
    {
        $this->pdo = $pdo ?: DBConnection::pdo();
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    /** Path relatif yang aman (`uploads/...` atau `storage/...`), atau null. */
    public static function bersihkanPath($path)
    {
        $path = ltrim(str_replace('\\', '/', trim((string)$path)), '/');
        if ($path === '' || strpos($path, "\0") !== false
            || !preg_match('#^(?:uploads|storage)/#', $path)) {
            return null;
        }
        foreach (explode('/', $path) as $bagian) {
            if ($bagian === '' || $bagian === '.' || $bagian === '..') {
                return null;
            }
        }
        return $path;
    }

    private static function folder($path)
    {
        $bagian = explode('/', $path);
        return count($bagian) > 2 ? strtolower($bagian[1]) : '';
    }

    /** Foto profil dan logo perusahaan tampil di banyak tempat tanpa token. */
    public function publik($path)
    {
        $folder = self::folder($path);
        if ($folder === 'profil' || $folder === 'perusahaan') {
            return true;
        }
        if ($folder === '') {
            return (bool)$this->cari('users', array('avatar'), $path);
        }
        return $folder === 'room_chat'
            && (bool)$this->cari('chat_rooms', array('avatar_url'), $path);
    }

    // ---- Tautan sementara -------------------------------------------------

    private function kunci()
    {
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS app_secrets (
            name VARCHAR(50) NOT NULL PRIMARY KEY,
            value VARCHAR(128) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $this->pdo->prepare('INSERT IGNORE INTO app_secrets (name, value) VALUES ("lampiran", ?)')
            ->execute(array(bin2hex(random_bytes(32))));
        return (string)$this->pdo->query('SELECT value FROM app_secrets WHERE name = "lampiran"')->fetchColumn();
    }

    private function tandaTangan($path, $exp)
    {
        return hash_hmac('sha256', $path . '|' . (int)$exp, $this->kunci());
    }

    public function buatTautan($path)
    {
        $exp = time() + self::UMUR_TAUTAN;
        return array('path' => $path, 'exp' => $exp, 'sig' => $this->tandaTangan($path, $exp));
    }

    public function tautanSah($path, $exp, $sig)
    {
        return (int)$exp >= time() && is_string($sig) && $sig !== ''
            && hash_equals($this->tandaTangan($path, $exp), $sig);
    }

    // ---- Aturan akses -----------------------------------------------------

    /** Panggil hanya setelah Auth::requireApi(). */
    public function boleh($path)
    {
        if ($this->publik($path) || Auth::isSuperAdmin()) {
            return true;
        }
        switch (self::folder($path)) {
            case 'slip_gaji':
            case 'pay_slip':
                return $this->milikKaryawan('pay_slips', array('file_path', 'file_url'), $path, 'pay_slip');
            case 'medical_claim':
            case 'medical_claims':
                return $this->milikKaryawan('medical_claims', array('receipt_path'), $path);
            case 'tiket_hr':
                return $this->bolehTiket($path);
            case 'dokumen_pribadi':
                return $this->milikKaryawan('employee_documents', array('file_path'), $path);
            case 'absensi':
                return $this->milikKaryawan('attendances', array('selfie_path', 'selfie_out_path', 'second_selfie_path'), $path)
                    || $this->bolehAbsensiAdmin($path);
            case 'resign':
                return $this->bolehResign($path);
            case 'performance':
                return $this->bolehPerformance($path);
            case 'room_chat':
                return $this->bolehChat($path);
            case 'pengumuman':
                return $this->bolehPengumuman($path);
            case 'peraturan_perusahaan':
            case 'regulations':
                foreach ($this->cari('company_regulations', array('file_path'), $path, 'regulation') as $row) {
                    if ($this->sePerusahaan($row)) {
                        return true;
                    }
                }
                return false;
            case 'cuti':
                return $this->milikKaryawan('leaves', array('attachment', 'attachment_path', 'lampiran', 'file_path'), $path);
            case 'izin_keluar':
                return $this->milikKaryawan('izin_keluar', array('attachment', 'attachment_path', 'lampiran', 'file_path'), $path);
        }
        return false;
    }

    private function punyaKolom($tabel, $kolom)
    {
        if (!isset($this->kolom[$tabel])) {
            $this->kolom[$tabel] = array();
            try {
                foreach ($this->pdo->query('SHOW COLUMNS FROM `' . $tabel . '`')->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $this->kolom[$tabel][$row['Field']] = true;
                }
            } catch (PDOException $e) {
                // Tabel fitur belum dibuat: tidak ada pemilik.
            }
        }
        return isset($this->kolom[$tabel][$kolom]);
    }

    /** Baris yang mencatat file ini, langsung atau lewat tabel lampiran bersama. */
    private function cari($tabel, array $kolom, $path, $entityType = null)
    {
        $where = array();
        $params = array();
        $nama = '/' . basename($path);
        foreach ($kolom as $k) {
            if ($this->punyaKolom($tabel, $k)) {
                $where[] = 'LOCATE(?, t.`' . $k . '`) > 0';
                $params[] = $nama;
            }
        }
        if ($entityType !== null && $this->punyaKolom($tabel, 'id')
            && $this->punyaKolom('hris_entity_attachments', 'file_path')) {
            $where[] = 't.id IN (SELECT a.entity_id FROM hris_entity_attachments a
                                 WHERE a.entity_type = ? AND LOCATE(?, a.file_path) > 0)';
            $params[] = $entityType;
            $params[] = $nama;
        }
        if (!$where) {
            return array();
        }
        $stmt = $this->pdo->prepare('SELECT t.* FROM `' . $tabel . '` t WHERE ' . implode(' OR ', $where));
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function sePerusahaan(array $row)
    {
        $companyId = Auth::companyId();
        if ($companyId === null) {
            return true;
        }
        $punya = isset($row['company_id']) ? (int)$row['company_id'] : 0;
        if ($punya <= 0 && !empty($row['employee_id'])) {
            $stmt = $this->pdo->prepare('SELECT company_id FROM employees WHERE id = ? LIMIT 1');
            $stmt->execute(array((int)$row['employee_id']));
            $punya = (int)$stmt->fetchColumn();
        }
        return $punya === (int)$companyId;
    }

    private function karyawanSendiri($employeeId)
    {
        return (int)$employeeId > 0 && (int)$employeeId === (int)Auth::employeeId();
    }

    private function hrAtauPemilik(array $row)
    {
        if ($this->karyawanSendiri(isset($row['employee_id']) ? $row['employee_id'] : 0)) {
            return true;
        }
        return Auth::isHr() && $this->sePerusahaan($row);
    }

    private function milikKaryawan($tabel, array $kolom, $path, $entityType = null)
    {
        foreach ($this->cari($tabel, $kolom, $path, $entityType) as $row) {
            if ($this->hrAtauPemilik($row)) {
                return true;
            }
        }
        return false;
    }

    private function bolehAbsensiAdmin($path)
    {
        foreach ($this->cari('admin_attendances', array('selfie_masuk', 'selfie_pulang', 'second_selfie_path'), $path) as $row) {
            if (Auth::isHr() && $this->sePerusahaan($row)) {
                return true;
            }
        }
        return false;
    }

    private function bolehTiket($path)
    {
        $tiket = $this->cari('hr_tickets', array(
            'attachment_path', 'attachments_json', 'hr_reply_file_path', 'reply_attachments_json'
        ), $path);
        foreach ($this->cari('hr_ticket_messages', array('attachment_path'), $path) as $pesan) {
            $stmt = $this->pdo->prepare('SELECT * FROM hr_tickets WHERE id = ? LIMIT 1');
            $stmt->execute(array((int)$pesan['ticket_id']));
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $tiket[] = $row;
            }
        }
        foreach ($tiket as $row) {
            if ($this->hrAtauPemilik($row) || (int)$row['user_id'] === (int)Auth::userId()) {
                return true;
            }
        }
        return false;
    }

    private function bolehResign($path)
    {
        $leaders = new LeaveLeaderService($this->pdo);
        $userId = (int)Auth::userId();
        foreach ($this->cari('resign_requests', array('attachment'), $path) as $row) {
            if ($this->hrAtauPemilik($row) || (int)$row['leader_id'] === $userId) {
                return true;
            }
            if (!$this->sePerusahaan($row)) {
                continue;
            }
            $heads = $leaders->ownDivisionHeads((int)$row['employee_id'], Auth::companyId());
            if (!$heads && strtolower((string)$row['status']) === 'pending_leader'
                && $leaders->isRegisteredLeader($userId, Auth::companyId())) {
                return true;
            }
            foreach ($heads as $head) {
                if ((int)$head['user_id'] === $userId) {
                    return true;
                }
            }
        }
        return false;
    }

    private function bolehPerformance($path)
    {
        foreach ($this->cari('performance_submissions', array('file_path', 'attachments_json'), $path, 'performance') as $row) {
            if ($this->hrAtauPemilik($row)
                || $this->karyawanSendiri(isset($row['target_employee_id']) ? $row['target_employee_id'] : 0)
                || (int)$row['atasan_tujuan_id'] === (int)Auth::userId()) {
                return true;
            }
        }
        return false;
    }

    private function bolehChat($path)
    {
        $userId = (int)Auth::userId();
        foreach ($this->cari('chat_messages', array('attachment_path', 'attachment_url'), $path) as $pesan) {
            $stmt = $this->pdo->prepare('SELECT * FROM chat_rooms WHERE id = ? LIMIT 1');
            $stmt->execute(array((int)$pesan['room_id']));
            $room = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$room || !$this->sePerusahaan($room)) {
                continue;
            }
            if ($room['room_type'] === 'company_general'
                || (int)$room['user_one_id'] === $userId
                || (int)$room['user_two_id'] === $userId) {
                return true;
            }
            $anggota = $this->pdo->prepare('SELECT 1 FROM chat_room_members WHERE room_id = ? AND user_id = ? LIMIT 1');
            $anggota->execute(array((int)$room['id'], $userId));
            if ($anggota->fetchColumn() !== false) {
                return true;
            }
        }
        return false;
    }

    private function bolehPengumuman($path)
    {
        $employeeId = (int)Auth::employeeId();
        foreach ($this->cari('notices', array('attachment'), $path) as $row) {
            $umum = !isset($row['company_id']) || $row['company_id'] === null;
            if (!$umum && !$this->sePerusahaan($row)) {
                continue;
            }
            $target = strtolower(trim((string)(isset($row['target_type']) ? $row['target_type'] : 'all')));
            if (Auth::isHr() || $target === '' || $target === 'all') {
                return true;
            }
            if ($target === 'division') {
                $stmt = $this->pdo->prepare(
                    'SELECT COALESCE(NULLIF(d.division_id, 0), NULLIF(e.division_id, 0))
                     FROM employees e LEFT JOIN departments d ON d.id = e.department_id
                     WHERE e.id = ? LIMIT 1'
                );
                $stmt->execute(array($employeeId));
                $divisi = (int)$stmt->fetchColumn();
                if ($divisi > 0 && $divisi === (int)$row['target_division_id']) {
                    return true;
                }
            } elseif ($target === 'selected') {
                $stmt = $this->pdo->prepare(
                    'SELECT 1 FROM notice_targets WHERE notice_id = ? AND (employee_id = ? OR user_id = ?) LIMIT 1'
                );
                $stmt->execute(array((int)$row['id'], $employeeId, (int)Auth::userId()));
                if ($stmt->fetchColumn() !== false) {
                    return true;
                }
            }
        }
        return false;
    }
}
