<?php

require_once __DIR__ . '/../common/DBConnection.php';
require_once __DIR__ . '/../common/Config.php';
require_once __DIR__ . '/../service/AttendanceLocationService.php';
require_once __DIR__ . '/../common/AttendanceSchema.php';
require_once __DIR__ . '/../service/AttendanceService.php';

class AttendanceReportService
{
    private $pdo;
    private $lastHolidays = array();

    public function __construct(PDO $pdo = null)
    {
        $this->pdo = $pdo ?: DBConnection::get();
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->ensureSecondColumns();
    }

    private function ensureSecondColumns()
    {
        AttendanceSchema::ensureSecondColumns(AttendanceSchema::EMPLOYEE_TABLE, $this->pdo);
        if ($this->hasTable('admin_attendances')) {
            AttendanceSchema::ensureSecondColumns(AttendanceSchema::ADMIN_TABLE, $this->pdo);
        }
    }

    private function hasTable($table)
    {
        return (bool)$this->pdo->query("SHOW TABLES LIKE '" . $table . "'")->fetchColumn();
    }

    private function hasColumn($table, $column)
    {
        $stmt = $this->pdo->query("SHOW COLUMNS FROM " . $table . " LIKE '" . $column . "'");
        return $stmt && $stmt->fetch() !== false;
    }

    private function secondClockInFullWib($value, $tanggal = null)
    {
        $value = trim((string)$value);
        if ($value === '' || $value === '00:00:00') {
            return null;
        }
        try {
            $tz = new DateTimeZone(Config::TIMEZONE);
            $tanggal = $tanggal ?: Config::companyToday();
            if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/', $value)) {
                $dt = new DateTimeImmutable($value, $tz);
            } else {
                $dt = new DateTimeImmutable($tanggal . ' ' . substr($value, 0, 8), $tz);
            }
            return $dt->setTimezone($tz)->format('Y-m-d H:i:s');
        } catch (Exception $e) {
            return $value;
        }
    }

    private function normalizeSecondSelfieUrl($path, $id, $scope = '')
    {
        $path = trim((string)$path);
        if ($path === '') {
            return null;
        }
        require_once __DIR__ . '/../helper/UploadStorage.php';
        $normalized = UploadStorage::normalizeAttachmentUrl($path);
        if ($normalized !== null) {
            return $normalized;
        }
        $url = 'selfie.php?id=' . (int)$id . '&type=second_clock_in';
        if ($scope !== '') {
            $url .= '&scope=' . rawurlencode($scope);
        }
        return AttendanceService::absoluteSelfieUrl($url);
    }

    private function pickColumn($table, array $candidates)
    {
        foreach ($candidates as $column) {
            if ($this->hasColumn($table, $column)) {
                return $column;
            }
        }
        return null;
    }

    private function jamMasukKerja($companyId = null)
    {
        if (!$this->hasTable('pengaturan_jam')) {
            return null;
        }
        if ($companyId !== null) {
            $stmt = $this->pdo->prepare('SELECT jam_masuk FROM pengaturan_jam WHERE company_id = ? ORDER BY id LIMIT 1');
            $stmt->execute(array((int)$companyId));
        } else {
            $stmt = $this->pdo->query('SELECT jam_masuk FROM pengaturan_jam ORDER BY id LIMIT 1');
        }
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || empty($row['jam_masuk'])) {
            return null;
        }
        return substr((string)$row['jam_masuk'], 0, 5);
    }

    private function holidayDates()
    {
        if (!$this->hasTable('holidays')) {
            return array();
        }
        require_once __DIR__ . '/HolidayService.php';
        $holidays = new HolidayService($this->pdo);
        $dates = $holidays->datesFor(null);
        $map = array();
        foreach ($dates as $date) {
            $date = (string)$date;
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                $map[$date] = true;
            }
        }
        return $map;
    }

    private function employeeRows($companyId = null)
    {
        $schedule = AttendanceService::getScheduledStartForCompany($companyId, $this->pdo);
        $jamMasukKerja = $schedule['scheduled_start_time'];
        $tolerance = (int)$schedule['tolerance_minutes'];
        $columns = array('a.id', 'a.employee_id', 'a.date', 'a.clock_in', 'a.clock_out',
            'a.total_work', 'a.status', 'a.latitude', 'a.longitude');
        foreach (array('gps_accuracy', 'selfie_path', 'selfie_out_path', 'is_late', 'late_minutes', 'punctuality_status', 'scheduled_start_time') as $column) {
            if ($this->hasColumn('attendances', $column)) {
                $columns[] = 'a.' . $column;
            }
        }
        foreach (array_keys(AttendanceSchema::secondColumnDefinitions()) as $column) {
            if ($this->hasColumn('attendances', $column)) {
                $columns[] = 'a.' . $column;
            }
        }
        $outLat = $this->pickColumn('attendances', array('out_latitude', 'latitude_pulang'));
        $outLng = $this->pickColumn('attendances', array('out_longitude', 'longitude_pulang'));
        if ($outLat) {
            $columns[] = 'a.' . $outLat . ' AS out_latitude';
        }
        if ($outLng) {
            $columns[] = 'a.' . $outLng . ' AS out_longitude';
        }
        $columns[] = 'e.first_name';
        $columns[] = 'e.last_name';
        $columns[] = 'e.user_name AS employee_nik';
        $columns[] = 'e.mobile_no AS phone';
        $columns[] = 'u.username';
        if ($this->hasTable('departments')) {
            $columns[] = 'd.name AS department_name';
        }
        if ($this->hasTable('employee_designations')) {
            $columns[] = 'dg.title AS designation_name';
        }

        $sql = 'SELECT ' . implode(', ', $columns) . '
                FROM attendances a
                LEFT JOIN employees e ON e.id = a.employee_id
                LEFT JOIN users u ON u.employee_id = e.id';
        if ($this->hasTable('departments')) {
            $sql .= ' LEFT JOIN departments d ON d.id = e.department_id';
        }
        if ($this->hasTable('employee_designations')) {
            $sql .= ' LEFT JOIN employee_designations dg ON dg.id = e.designation_id';
        }
        $params = array();
        if ($this->hasColumn('attendances', 'deleted_at')) {
            $sql .= ' WHERE a.deleted_at IS NULL';
        }
        if ($companyId !== null) {
            $sql .= ($this->hasColumn('attendances', 'deleted_at') ? ' AND' : ' WHERE') . ' a.company_id = ?';
            $params[] = (int)$companyId;
        }
        $sql .= ' ORDER BY a.date DESC, a.clock_in DESC, a.id DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $result = array();
        foreach ($rows as $row) {
            $nama = trim((string)$row['first_name'] . ' ' . (string)$row['last_name']);
            if ($nama === '') {
                $nama = (string)($row['username'] ?: $row['employee_nik'] ?: '-');
            }
            $clockInRaw = isset($row['clock_in']) ? $row['clock_in'] : null;
            $clockInEval = $clockInRaw;
            if ($clockInEval && strpos((string)$clockInEval, '-') === false) {
                $clockInEval = (string)$row['date'] . ' ' . substr((string)$clockInEval, 0, 8);
            }
            $punct = AttendanceService::evaluateAttendancePunctuality($clockInEval, $jamMasukKerja, $tolerance);
            $result[] = array(
                'id' => (int)$row['id'],
                'record_type' => 'employee',
                'employee_id' => $row['employee_id'] !== null ? (int)$row['employee_id'] : null,
                'admin_id' => null,
                'nama' => $nama,
                'employee_name' => $nama,
                'first_name' => (string)$row['first_name'],
                'last_name' => (string)$row['last_name'],
                'username' => $row['username'],
                'employee_nik' => $row['employee_nik'],
                'phone' => isset($row['phone']) ? (string)$row['phone'] : '',
                'department_name' => isset($row['department_name']) ? $row['department_name'] : '',
                'designation_name' => isset($row['designation_name']) ? $row['designation_name'] : '',
                'department' => isset($row['department_name']) ? $row['department_name'] : '',
                'jabatan' => isset($row['designation_name']) ? $row['designation_name'] : '',
                'tanggal' => $row['date'],
                'date' => $row['date'],
                'clock_in' => $row['clock_in'],
                'jam_masuk' => $row['clock_in'],
                'clock_out' => $row['clock_out'],
                'jam_pulang' => $row['clock_out'],
                'total_work' => $row['total_work'],
                'status' => (string)$row['status'] !== '' ? (string)$row['status'] : 'recorded',
                'is_late' => (bool)$punct['is_late'],
                'late_minutes' => (int)$punct['late_minutes'],
                'punctuality_status' => $punct['punctuality_status'],
                'status_ketepatan' => $punct['status_ketepatan'],
                'scheduled_start_time' => $punct['scheduled_start_time'],
                'jam_masuk_kantor' => $punct['jam_masuk_kantor'],
                'terlambat' => (bool)$punct['is_late'],
                'jam_masuk_kerja' => $punct['scheduled_start_time'],
                'latitude' => $row['latitude'],
                'longitude' => $row['longitude'],
                'out_latitude' => isset($row['out_latitude']) ? $row['out_latitude'] : null,
                'out_longitude' => isset($row['out_longitude']) ? $row['out_longitude'] : null,
                'gps_accuracy' => isset($row['gps_accuracy']) ? $row['gps_accuracy'] : null,
                'selfie_path' => isset($row['selfie_path']) ? $row['selfie_path'] : null,
                'selfie_out_path' => isset($row['selfie_out_path']) ? $row['selfie_out_path'] : null,
                'selfie_in_url' => !empty($row['selfie_path'])
                    ? AttendanceService::absoluteSelfieUrl('selfie.php?id=' . (int)$row['id'] . '&type=in') : null,
                'selfie_out_url' => !empty($row['selfie_out_path'])
                    ? AttendanceService::absoluteSelfieUrl('selfie.php?id=' . (int)$row['id'] . '&type=out') : null,
                'selfie_url' => !empty($row['selfie_path'])
                    ? AttendanceService::absoluteSelfieUrl('selfie.php?id=' . (int)$row['id'] . '&type=in') : null,
                'checkout_selfie_url' => !empty($row['selfie_out_path'])
                    ? AttendanceService::absoluteSelfieUrl('selfie.php?id=' . (int)$row['id'] . '&type=out') : null,
                'pulang_selfie_url' => !empty($row['selfie_out_path'])
                    ? AttendanceService::absoluteSelfieUrl('selfie.php?id=' . (int)$row['id'] . '&type=out') : null,
                'has_second_clock_in' => (!empty($row['second_clock_in']) || !empty($row['second_selfie_path'])),
                'second_clock_in' => $this->secondClockInFullWib(
                    isset($row['second_clock_in']) ? $row['second_clock_in'] : null,
                    isset($row['date']) ? $row['date'] : null
                ),
                'jam_absen_kedua' => $this->secondClockInFullWib(
                    isset($row['second_clock_in']) ? $row['second_clock_in'] : null,
                    isset($row['date']) ? $row['date'] : null
                ),
                'second_selfie_url' => $this->normalizeSecondSelfieUrl(isset($row['second_selfie_path']) ? $row['second_selfie_path'] : '', (int)$row['id'], ''),
                'foto_absen_kedua' => $this->normalizeSecondSelfieUrl(isset($row['second_selfie_path']) ? $row['second_selfie_path'] : '', (int)$row['id'], ''),
                'second_latitude' => isset($row['second_latitude']) ? $row['second_latitude'] : null,
                'second_longitude' => isset($row['second_longitude']) ? $row['second_longitude'] : null,
                'second_location_name' => isset($row['second_location_name']) ? $row['second_location_name'] : null,
            );
        }
        return $result;
    }

    private function adminRows($companyId = null)
    {
        if (!$this->hasTable('admin_attendances')) {
            return array();
        }
        $schedule = AttendanceService::getScheduledStartForCompany($companyId, $this->pdo);
        $jamMasukKerja = $schedule['scheduled_start_time'];
        $tolerance = (int)$schedule['tolerance_minutes'];
        $columns = array('aa.id', 'aa.admin_id', 'aa.tanggal', 'aa.waktu_masuk', 'aa.waktu_pulang',
            'aa.latitude_masuk', 'aa.longitude_masuk', 'aa.latitude_pulang', 'aa.longitude_pulang',
            'aa.selfie_masuk', 'aa.selfie_pulang');
        foreach (array('is_late', 'late_minutes', 'punctuality_status', 'scheduled_start_time') as $column) {
            if ($this->hasColumn('admin_attendances', $column)) {
                $columns[] = 'aa.' . $column;
            }
        }
        foreach (array_keys(AttendanceSchema::secondColumnDefinitions()) as $column) {
            if ($this->hasColumn('admin_attendances', $column)) {
                $columns[] = 'aa.' . $column;
            }
        }
        if ($this->hasTable('admins')) {
            $columns[] = 'a.name AS admin_name';
        }
        if ($this->hasColumn('users', 'admin_id')) {
            $columns[] = 'u.username';
        }
        $sql = 'SELECT ' . implode(', ', $columns) . ' FROM admin_attendances aa';
        if ($this->hasTable('admins')) {
            $sql .= ' LEFT JOIN admins a ON a.id = aa.admin_id';
        }
        if ($this->hasColumn('users', 'admin_id')) {
            $sql .= ' LEFT JOIN users u ON u.admin_id = aa.admin_id';
        }
        $params = array();
        if ($companyId !== null) {
            $sql .= ' WHERE aa.company_id = ?';
            $params[] = (int)$companyId;
        }
        $sql .= ' ORDER BY aa.tanggal DESC, aa.waktu_masuk DESC, aa.id DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $result = array();
        foreach ($rows as $row) {
            $nama = trim((string)(isset($row['admin_name']) ? $row['admin_name'] : ''));
            if ($nama === '') {
                $nama = trim((string)(isset($row['username']) ? $row['username'] : ''));
            }
            if ($nama === '') {
                $nama = 'HR / Admin';
            }
            $clockInRaw = isset($row['waktu_masuk']) ? $row['waktu_masuk'] : null;
            $clockInEval = $clockInRaw;
            if ($clockInEval && strpos((string)$clockInEval, '-') === false) {
                $clockInEval = (string)$row['tanggal'] . ' ' . substr((string)$clockInEval, 0, 8);
            }
            $punct = AttendanceService::evaluateAttendancePunctuality($clockInEval, $jamMasukKerja, $tolerance);
            $result[] = array(
                'id' => (int)$row['id'],
                'record_type' => 'admin',
                'employee_id' => null,
                'admin_id' => (int)$row['admin_id'],
                'nama' => $nama,
                'employee_name' => $nama,
                'first_name' => $nama,
                'last_name' => '',
                'username' => isset($row['username']) ? $row['username'] : null,
                'employee_nik' => isset($row['username']) ? $row['username'] : null,
                'phone' => '',
                'department_name' => 'HR / Admin',
                'designation_name' => 'HR / Admin',
                'department' => 'HR / Admin',
                'jabatan' => 'HR / Admin',
                'tanggal' => $row['tanggal'],
                'date' => $row['tanggal'],
                'clock_in' => $row['waktu_masuk'],
                'jam_masuk' => $row['waktu_masuk'],
                'clock_out' => $row['waktu_pulang'],
                'jam_pulang' => $row['waktu_pulang'],
                'total_work' => null,
                'status' => 'recorded',
                'is_late' => (bool)$punct['is_late'],
                'late_minutes' => (int)$punct['late_minutes'],
                'punctuality_status' => $punct['punctuality_status'],
                'status_ketepatan' => $punct['status_ketepatan'],
                'scheduled_start_time' => $punct['scheduled_start_time'],
                'jam_masuk_kantor' => $punct['jam_masuk_kantor'],
                'terlambat' => (bool)$punct['is_late'],
                'jam_masuk_kerja' => $punct['scheduled_start_time'],
                'latitude' => $row['latitude_masuk'],
                'longitude' => $row['longitude_masuk'],
                'out_latitude' => $row['latitude_pulang'],
                'out_longitude' => $row['longitude_pulang'],
                'gps_accuracy' => null,
                'selfie_path' => $row['selfie_masuk'],
                'selfie_out_path' => $row['selfie_pulang'],
                'selfie_in_url' => !empty($row['selfie_masuk']) ? AttendanceService::absoluteSelfieUrl('selfie.php?id=' . (int)$row['id'] . '&type=in&scope=admin') : null,
                'selfie_out_url' => !empty($row['selfie_pulang']) ? AttendanceService::absoluteSelfieUrl('selfie.php?id=' . (int)$row['id'] . '&type=out&scope=admin') : null,
                'selfie_url' => !empty($row['selfie_masuk']) ? AttendanceService::absoluteSelfieUrl('selfie.php?id=' . (int)$row['id'] . '&type=in&scope=admin') : null,
                'checkout_selfie_url' => !empty($row['selfie_pulang']) ? AttendanceService::absoluteSelfieUrl('selfie.php?id=' . (int)$row['id'] . '&type=out&scope=admin') : null,
                'pulang_selfie_url' => !empty($row['selfie_pulang']) ? AttendanceService::absoluteSelfieUrl('selfie.php?id=' . (int)$row['id'] . '&type=out&scope=admin') : null,
                'has_second_clock_in' => (!empty($row['second_clock_in']) || !empty($row['second_selfie_path'])),
                'second_clock_in' => $this->secondClockInFullWib(isset($row['second_clock_in']) ? $row['second_clock_in'] : null, isset($row['tanggal']) ? $row['tanggal'] : null),
                'jam_absen_kedua' => $this->secondClockInFullWib(isset($row['second_clock_in']) ? $row['second_clock_in'] : null, isset($row['tanggal']) ? $row['tanggal'] : null),
                'second_selfie_url' => $this->normalizeSecondSelfieUrl(isset($row['second_selfie_path']) ? $row['second_selfie_path'] : '', (int)$row['id'], 'admin'),
                'foto_absen_kedua' => $this->normalizeSecondSelfieUrl(isset($row['second_selfie_path']) ? $row['second_selfie_path'] : '', (int)$row['id'], 'admin'),
                'second_latitude' => isset($row['second_latitude']) ? $row['second_latitude'] : null,
                'second_longitude' => isset($row['second_longitude']) ? $row['second_longitude'] : null,
                'second_location_name' => isset($row['second_location_name']) ? $row['second_location_name'] : null,
            );
        }
        return $result;
    }

    private function officeLocations($companyId)
    {
        if (!$this->hasTable('office_locations')) {
            return array();
        }
        if ($companyId !== null) {
            $stmt = $this->pdo->prepare('SELECT nama_lokasi, latitude, longitude FROM office_locations WHERE company_id = ?');
            $stmt->execute(array((int)$companyId));
        } else {
            $stmt = $this->pdo->query('SELECT nama_lokasi, latitude, longitude FROM office_locations');
        }
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function resolveHistoryLocationName(array $row, array $locations)
    {
        if (!empty($row['stored_location_name'])) {
            return (string)$row['stored_location_name'];
        }
        $lat = isset($row['latitude']) ? (float)$row['latitude'] : 0.0;
        $lng = isset($row['longitude']) ? (float)$row['longitude'] : 0.0;
        if (abs($lat) < 0.0000001 && abs($lng) < 0.0000001) {
            return null;
        }
        $nearest = null;
        $minDistance = null;
        foreach ($locations as $location) {
            $distance = AttendanceLocationService::distanceMeters(
                $lat,
                $lng,
                (float)$location['latitude'],
                (float)$location['longitude']
            );
            if ($minDistance === null || $distance < $minDistance) {
                $minDistance = $distance;
                $nearest = $location;
            }
        }
        return $nearest && !empty($nearest['nama_lokasi']) ? (string)$nearest['nama_lokasi'] : null;
    }

    private function normalizeHistoryStatus(array $row, $jamMasukKerja, $toleranceMinutes = 0)
    {
        $raw = strtolower(trim((string)(isset($row['raw_status']) ? $row['raw_status'] : '')));
        if ($raw === 'alpa') {
            return 'alpha';
        }
        if (in_array($raw, array('izin', 'cuti', 'alpha'), true)) {
            return $raw;
        }
        $clockIn = trim((string)(isset($row['clock_in']) ? $row['clock_in'] : ''));
        if ($clockIn === '' || $clockIn === '00:00:00') {
            return 'alpha';
        }
        $clockEval = $clockIn;
        if (strpos($clockEval, '-') === false && !empty($row['date'])) {
            $clockEval = (string)$row['date'] . ' ' . substr($clockIn, 0, 8);
        }
        $punct = AttendanceService::evaluateAttendancePunctuality($clockEval, $jamMasukKerja ?: '08:00', (int)$toleranceMinutes);
        return $punct['is_late'] ? 'terlambat' : 'hadir';
    }

    public function history(array $filters = array())
    {
        $companyId = isset($filters['company_id']) && $filters['company_id'] !== null
            ? (int)$filters['company_id'] : null;
        $start = isset($filters['start_date']) ? trim((string)$filters['start_date']) : '';
        $end = isset($filters['end_date']) ? trim((string)$filters['end_date']) : '';

        if ($start === '' && $end === '') {
            $end = Config::companyToday();
            $start = Config::companyNow()->modify('-29 days')->format('Y-m-d');
        } elseif ($start === '') {
            $parsedEnd = DateTime::createFromFormat('!Y-m-d', $end);
            $start = $parsedEnd
                ? $parsedEnd->modify('-29 days')->format('Y-m-d')
                : Config::companyNow()->modify('-29 days')->format('Y-m-d');
        } elseif ($end === '') {
            $end = Config::companyToday();
        }

        $workColumn = $this->pickColumn('attendances', array('work_duration', 'total_work', 'working_hours'));
        $locationColumn = $this->pickColumn('attendances', array('location_name', 'nama_lokasi', 'location'));

        $columns = array(
            'a.id', 'a.employee_id', 'a.date', 'a.clock_in', 'a.clock_out',
            'a.latitude', 'a.longitude', 'a.status AS raw_status'
        );
        $columns[] = $workColumn !== null ? 'a.' . $workColumn . ' AS work_duration' : 'NULL AS work_duration';
        $columns[] = $locationColumn !== null
            ? 'a.' . $locationColumn . ' AS stored_location_name'
            : 'NULL AS stored_location_name';
        $columns[] = 'TRIM(CONCAT_WS(" ", e.first_name, e.last_name)) AS employee_name';
        $columns[] = 'u.username AS user_username';
        $columns[] = 'e.user_name AS employee_username';
        $columns[] = $this->hasColumn('employees', 'nik') ? 'e.nik AS nik' : 'NULL AS nik';
        $columns[] = $this->hasTable('divisions') ? 'dv.name AS division_name' : 'NULL AS division_name';
        foreach (array('second_clock_in', 'second_selfie_path', 'second_latitude', 'second_longitude', 'second_location_name') as $column) {
            $columns[] = $this->hasColumn('attendances', $column) ? 'a.' . $column : 'NULL AS ' . $column;
        }

        $sql = 'SELECT ' . implode(', ', $columns) . '
                FROM attendances a
                LEFT JOIN employees e ON e.id = a.employee_id
                LEFT JOIN users u ON u.employee_id = e.id';
        if ($this->hasTable('divisions')) {
            $sql .= ' LEFT JOIN divisions dv ON dv.id = e.division_id';
        }
        $where = array();
        $params = array();
        if ($this->hasColumn('attendances', 'deleted_at')) {
            $where[] = 'a.deleted_at IS NULL';
        }
        if ($companyId !== null && $this->hasColumn('attendances', 'company_id')) {
            $where[] = 'a.company_id = ?';
            $params[] = (int)$companyId;
        }
        if ($start !== '') {
            $where[] = 'a.date >= ?';
            $params[] = $start;
        }
        if ($end !== '') {
            $where[] = 'a.date <= ?';
            $params[] = $end;
        }
        $employeeId = isset($filters['employee_id']) ? (int)$filters['employee_id'] : 0;
        if ($employeeId > 0) {
            $where[] = 'a.employee_id = ?';
            $params[] = $employeeId;
        }
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY a.date DESC, a.clock_in DESC, a.id DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $schedule = AttendanceService::getScheduledStartForCompany($companyId, $this->pdo);
        $jamMasukKerja = $schedule['scheduled_start_time'];
        $tolerance = (int)$schedule['tolerance_minutes'];
        $locations = $this->officeLocations($companyId);
        $statusFilter = isset($filters['status']) ? strtolower(trim((string)$filters['status'])) : '';
        $allowedStatus = array('hadir', 'terlambat', 'izin', 'cuti', 'alpha');

        $result = array();
        foreach ($rows as $row) {
            $status = $this->normalizeHistoryStatus($row, $jamMasukKerja, $tolerance);
            if (in_array($statusFilter, $allowedStatus, true) && $status !== $statusFilter) {
                continue;
            }
            $name = trim((string)$row['employee_name']);
            if ($name === '') {
                $name = (string)($row['user_username'] ?: $row['employee_username'] ?: '-');
            }
            $nik = (string)$row['nik'];
            if ($nik === '') {
                $nik = (string)$row['employee_username'];
            }
            $clockOut = AttendanceService::normalizedTime(isset($row['clock_out']) ? $row['clock_out'] : null);
            $workDuration = $row['work_duration'] !== null ? (float)$row['work_duration'] : null;
            $clockInRaw = isset($row['clock_in']) ? $row['clock_in'] : null;
            $clockEval = $clockInRaw;
            if ($clockEval && strpos((string)$clockEval, '-') === false && !empty($row['date'])) {
                $clockEval = (string)$row['date'] . ' ' . substr((string)$clockEval, 0, 8);
            }
            $punct = AttendanceService::evaluateAttendancePunctuality($clockEval, $jamMasukKerja, $tolerance);
            $result[] = array(
                'id' => (int)$row['id'],
                'employee_id' => $row['employee_id'] !== null ? (int)$row['employee_id'] : null,
                'employee_name' => $name,
                'nik' => $nik,
                'division_name' => (string)$row['division_name'],
                'date' => (string)$row['date'],
                'clock_in' => (string)$row['clock_in'],
                'clock_out' => $clockOut !== null ? $clockOut : '-',
                'work_duration' => ($clockOut !== null && $workDuration !== null) ? $workDuration : '-',
                'status' => $status,
                'is_late' => (bool)$punct['is_late'],
                'late_minutes' => (int)$punct['late_minutes'],
                'punctuality_status' => $punct['punctuality_status'],
                'status_ketepatan' => $punct['status_ketepatan'],
                'scheduled_start_time' => $punct['scheduled_start_time'],
                'jam_masuk_kantor' => $punct['jam_masuk_kantor'],
                'terlambat' => (bool)$punct['is_late'],
                'jam_masuk_kerja' => $punct['scheduled_start_time'],
                'location_name' => $this->resolveHistoryLocationName($row, $locations),
                'has_second_clock_in' => (!empty($row['second_clock_in']) || !empty($row['second_selfie_path'])),
                'second_clock_in' => $this->secondClockInFullWib(
                    isset($row['second_clock_in']) ? $row['second_clock_in'] : null,
                    isset($row['date']) ? $row['date'] : null
                ),
                'jam_absen_kedua' => $this->secondClockInFullWib(
                    isset($row['second_clock_in']) ? $row['second_clock_in'] : null,
                    isset($row['date']) ? $row['date'] : null
                ),
                'second_selfie_url' => $this->normalizeSecondSelfieUrl(isset($row['second_selfie_path']) ? $row['second_selfie_path'] : '', (int)$row['id'], ''),
                'foto_absen_kedua' => $this->normalizeSecondSelfieUrl(isset($row['second_selfie_path']) ? $row['second_selfie_path'] : '', (int)$row['id'], ''),
                'second_latitude' => isset($row['second_latitude']) ? $row['second_latitude'] : null,
                'second_longitude' => isset($row['second_longitude']) ? $row['second_longitude'] : null,
                'second_location_name' => isset($row['second_location_name']) ? $row['second_location_name'] : null
            );
        }
        return $result;
    }

    public function all(array $filters = array())
    {
        $companyId = isset($filters['company_id']) && $filters['company_id'] !== null
            ? (int)$filters['company_id'] : null;
        $rows = array_merge($this->employeeRows($companyId), $this->adminRows($companyId));
        $tanggal = isset($filters['tanggal']) ? trim((string)$filters['tanggal']) : '';
        if ($tanggal === '' && isset($filters['date'])) {
            $tanggal = trim((string)$filters['date']);
        }
        $start = isset($filters['start_date']) ? trim((string)$filters['start_date']) : '';
        $end = isset($filters['end_date']) ? trim((string)$filters['end_date']) : '';
        $keyword = isset($filters['keyword']) ? trim((string)$filters['keyword']) : '';

        $filtered = array();
        foreach ($rows as $row) {
            if ($tanggal !== '' && (string)$row['tanggal'] !== $tanggal) {
                continue;
            }
            if ($start !== '' && (string)$row['tanggal'] < $start) {
                continue;
            }
            if ($end !== '' && (string)$row['tanggal'] > $end) {
                continue;
            }
            if ($keyword !== '') {
                $haystack = (string)$row['nama'] . ' ' . (string)$row['username'] . ' ' . (string)$row['employee_nik'];
                if (stripos($haystack, $keyword) === false) {
                    continue;
                }
            }
            $filtered[] = $row;
        }

        $holidayDates = $this->holidayDates();
        $holidayList = array();
        foreach ($holidayDates as $date => $unused) {
            $date = (string)$date;
            if ($tanggal !== '' && $date !== $tanggal) {
                continue;
            }
            if ($start !== '' && $date < $start) {
                continue;
            }
            if ($end !== '' && $date > $end) {
                continue;
            }
            $holidayList[] = $date;
        }
        sort($holidayList);
        $this->lastHolidays = $holidayList;

        usort($filtered, function ($a, $b) {
            $cmp = strcmp((string)$b['tanggal'], (string)$a['tanggal']);
            if ($cmp !== 0) {
                return $cmp;
            }
            $cmp = strcmp((string)$b['clock_in'], (string)$a['clock_in']);
            if ($cmp !== 0) {
                return $cmp;
            }
            return (int)$b['id'] - (int)$a['id'];
        });
        return $filtered;
    }

    public function holidays()
    {
        return $this->lastHolidays;
    }

    public function paginate(array $rows, $page = 1, $perPage = 15)
    {
        $page = max(1, (int)$page);
        $perPage = min(100, max(1, (int)$perPage));
        return array(
            'items' => array_slice($rows, ($page - 1) * $perPage, $perPage),
            'total' => count($rows),
            'page' => $page,
            'per_page' => $perPage,
            'holidays' => $this->lastHolidays,
        );
    }
}
