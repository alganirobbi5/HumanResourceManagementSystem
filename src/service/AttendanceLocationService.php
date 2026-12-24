<?php

require_once __DIR__ . '/../common/DBConnection.php';
require_once __DIR__ . '/CompanyProfileService.php';

class AttendanceLocationService
{
    private $pdo;

    public function __construct(PDO $pdo = null)
    {
        $this->pdo = $pdo ?: DBConnection::pdo();
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    /** company_id dari token/sesi, dengan fallback ke karyawan/admin. */
    public function resolveCompanyId($companyId = null, array $user = array())
    {
        if ($companyId !== null && (int)$companyId > 0) {
            return (int)$companyId;
        }
        if (!empty($user['employee_id'])) {
            $stmt = $this->pdo->prepare('SELECT company_id FROM employees WHERE id = ? LIMIT 1');
            $stmt->execute(array((int)$user['employee_id']));
            $value = $stmt->fetchColumn();
            if ($value !== false && $value !== null && (int)$value > 0) {
                return (int)$value;
            }
        }
        if (!empty($user['admin_id'])) {
            try {
                $hasColumn = $this->pdo->query("SHOW COLUMNS FROM admins LIKE 'company_id'")->fetch();
                if ($hasColumn) {
                    $stmt = $this->pdo->prepare('SELECT company_id FROM admins WHERE id = ? LIMIT 1');
                    $stmt->execute(array((int)$user['admin_id']));
                    $value = $stmt->fetchColumn();
                    if ($value !== false && $value !== null && (int)$value > 0) {
                        return (int)$value;
                    }
                }
            } catch (PDOException $e) {
                // Tabel admins opsional.
            }
        }
        if (!empty($user['id'])) {
            $hasColumn = $this->pdo->query("SHOW COLUMNS FROM users LIKE 'company_id'")->fetch();
            if ($hasColumn) {
                $stmt = $this->pdo->prepare('SELECT company_id FROM users WHERE id = ? LIMIT 1');
                $stmt->execute(array((int)$user['id']));
                $value = $stmt->fetchColumn();
                if ($value !== false && $value !== null && (int)$value > 0) {
                    return (int)$value;
                }
            }
        }
        return null;
    }

    /** Terima "6,2" maupun "6.2" secara aman. */
    public function coordinate($value, $label)
    {
        if ($value === null || (string)$value === '') {
            throw new InvalidArgumentException('Koordinat ' . $label . ' wajib diisi', 422);
        }
        $normalized = str_replace(',', '.', trim((string)$value));
        if (!is_numeric($normalized)) {
            throw new InvalidArgumentException('Koordinat ' . $label . ' tidak valid', 422);
        }
        return (float)$normalized;
    }

    public function accuracy($value)
    {
        if ($value === null || (string)$value === '' || !is_numeric(str_replace(',', '.', (string)$value))) {
            return 0.0;
        }
        return min(50.0, max(0.0, (float)str_replace(',', '.', (string)$value)));
    }

    /** Seluruh lokasi kantor milik perusahaan (bukan hanya satu baris). */
    public function locations($companyId)
    {
        if ($companyId === null) {
            return array();
        }
        $stmt = $this->pdo->prepare('SELECT * FROM office_locations WHERE company_id = ? ORDER BY id');
        $stmt->execute(array((int)$companyId));
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function distanceMeters($lat1, $lng1, $lat2, $lng2)
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) * sin($dLat / 2) +
            cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
            sin($dLng / 2) * sin($dLng / 2);
        $a = max(0.0, min(1.0, $a));
        return 6371000 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    /**
     * Aturan lokasi absen yang berlaku. Dipakai validasi absen dan peta di
     * aplikasi agar batas yang terlihat selalu sama dengan batas di server.
     *
     * mode: location = dikunci ke satu lokasi, company = semua lokasi kantor
     * perusahaan, free = bebas absen di mana saja.
     */
    public function rule($companyId = null, $employeeId = null)
    {
        $mode = 'company';
        $profileService = new CompanyProfileService($this->pdo);
        $locationRequired = $companyId !== null ? $profileService->isLocationRequired($companyId) : true;

        // Kunci lokasi per karyawan: jika diatur, karyawan hanya boleh absen di
        // lokasi yang dipilih HR. Nilai 0 berarti bebas absen.
        $forcedLocationId = null;
        if ($employeeId !== null && (int)$employeeId > 0) {
            try {
                $hasColumn = $this->pdo
                    ->query("SHOW COLUMNS FROM employees LIKE 'location_locked'")
                    ->fetch();
                if ($hasColumn) {
                    $hasLocationColumn = $this->pdo
                        ->query("SHOW COLUMNS FROM employees LIKE 'locked_location_id'")
                        ->fetch();
                    $sqlLock = $hasLocationColumn
                        ? 'SELECT location_locked, locked_location_id FROM employees WHERE id = ? LIMIT 1'
                        : 'SELECT location_locked FROM employees WHERE id = ? LIMIT 1';
                    $stmtLock = $this->pdo->prepare($sqlLock);
                    $stmtLock->execute(array((int)$employeeId));
                    $lockRow = $stmtLock->fetch(PDO::FETCH_ASSOC);
                    if ($lockRow) {
                        $lockValue = $lockRow['location_locked'];
                        if ($lockValue !== null) {
                            $locationRequired = ((int)$lockValue) === 1;
                        }
                        if ($hasLocationColumn
                            && isset($lockRow['locked_location_id'])
                            && (int)$lockRow['locked_location_id'] > 0) {
                            $forcedLocationId = (int)$lockRow['locked_location_id'];
                        }
                    }
                }
            } catch (PDOException $e) {
            }
        }

        $locations = $this->locations($companyId);
        if ($forcedLocationId !== null) {
            $terpilih = array_values(array_filter(
                $locations,
                function ($lokasi) use ($forcedLocationId) {
                    return (int)$lokasi['id'] === $forcedLocationId;
                }
            ));
            if ($terpilih) {
                $locations = $terpilih;
                $locationRequired = true;
                $mode = 'location';
            }
        }
        return array(
            'mode' => $locationRequired ? $mode : 'free',
            'location_required' => $locationRequired,
            'locations' => $locations
        );
    }

    /**
     * Validasi semua titik kantor; mengembalikan lokasi terdekat beserta
     * jarak dan batas efektif (radius + toleransi akurasi GPS).
     */
    public function validate($latitude, $longitude, $gpsAccuracy = null, $companyId = null, $employeeId = null)
    {
        $latitude = $this->coordinate($latitude, 'latitude');
        $longitude = $this->coordinate($longitude, 'longitude');
        if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
            throw new InvalidArgumentException('Koordinat GPS berada di luar rentang yang valid', 422);
        }
        if (abs($latitude) < 0.0000001 && abs($longitude) < 0.0000001) {
            throw new InvalidArgumentException('Koordinat GPS tidak valid (0,0)', 422);
        }

        $rule = $this->rule($companyId, $employeeId);
        $locations = $rule['locations'];
        $locationRequired = $rule['location_required'];
        $tolerance = $this->accuracy($gpsAccuracy);
        $nearest = null;
        $minDistance = null;
        foreach ($locations as $location) {
            $distance = self::distanceMeters(
                $latitude,
                $longitude,
                (float)$location['latitude'],
                (float)$location['longitude']
            );
            if ($minDistance === null || $distance < $minDistance) {
                $minDistance = $distance;
                $nearest = $location;
            }
        }

        if (!$locationRequired) {
            return array(
                'latitude' => $latitude,
                'longitude' => $longitude,
                'gps_accuracy' => $tolerance,
                'min_distance' => $minDistance,
                'nearest_location' => $nearest,
                'radius_meter' => $nearest ? (float)$nearest['radius_meter'] : 0.0,
                'effective_radius' => $nearest ? ((float)$nearest['radius_meter'] + $tolerance) : 0.0,
                'location_required' => false
            );
        }

        if (!$locations) {
            throw new InvalidArgumentException('Lokasi kantor belum diatur untuk perusahaan Anda', 422);
        }

        $radius = (float)$nearest['radius_meter'];
        $effectiveRadius = $radius + $tolerance;
        if ($minDistance > $effectiveRadius) {
            throw new InvalidArgumentException(sprintf(
                'Anda berada di luar lokasi absensi yang diizinkan (Jarak: %d m dari %s, batas: %s m)',
                (int)round($minDistance),
                (string)$nearest['nama_lokasi'],
                (string)$radius
            ), 400);
        }

        return array(
            'latitude' => $latitude,
            'longitude' => $longitude,
            'gps_accuracy' => $tolerance,
            'min_distance' => $minDistance,
            'nearest_location' => $nearest,
            'radius_meter' => $radius,
            'effective_radius' => $effectiveRadius,
            'location_required' => true
        );
    }
}
