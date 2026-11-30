<?php

require_once __DIR__ . '/CompanyOptionService.php';

class LeaveCategoryService
{
    const HALF_DAY = 'Cuti Setengah Hari';
    const ANNUAL = 'Cuti Tahunan';

    public static function categories()
    {
        return array(
            'Cuti Khusus',
            self::ANNUAL,
            'Cuti Sakit',
            'Alpa',
            'Cuti Unpaid',
            self::HALF_DAY
        );
    }

    public static function key($label)
    {
        return CompanyOptionService::key($label);
    }

    private static function defaultMap()
    {
        $map = array();
        foreach (self::categories() as $label) {
            $map[self::key($label)] = array(
                'label' => $label,
                'deducts_quota' => in_array($label, array(self::ANNUAL, self::HALF_DAY), true) ? 1 : 0,
                'is_half_day' => $label === self::HALF_DAY ? 1 : 0
            );
        }
        return $map;
    }

    private static function categoryMap($companyId = null, PDO $pdo = null)
    {
        if ($companyId === null) {
            try {
                require_once __DIR__ . '/../common/Auth.php';
                $companyId = Auth::companyId();
            } catch (Exception $e) {
                $companyId = null;
            }
        }
        if ($companyId === null) {
            return self::defaultMap();
        }
        try {
            $custom = CompanyOptionService::map(CompanyOptionService::GROUP_LEAVE, $companyId, $pdo, true);
        } catch (Exception $e) {
            return self::defaultMap();
        }
        return $custom ? $custom : self::defaultMap();
    }

    /** Validasi kategori, jam, dan tanggal; mengembalikan nilai siap simpan. */
    public static function normalize($category, $startDate, $endDate, $startTime = null, $endTime = null, $companyId = null, PDO $pdo = null)
    {
        $category = trim((string)$category);
        if ($category === '') {
            $category = self::ANNUAL;
        }
        $map = self::categoryMap($companyId, $pdo);
        $key = self::key($category);
        if (!isset($map[$key])) {
            throw new InvalidArgumentException('Kategori cuti tidak valid', 422);
        }
        $option = $map[$key];
        $category = $option['label'];
        if (!self::isValidDate($startDate) || !self::isValidDate($endDate)) {
            throw new InvalidArgumentException('Format tanggal tidak valid', 422);
        }

        $startTime = is_string($startTime) ? trim($startTime) : '';
        $endTime = is_string($endTime) ? trim($endTime) : '';
        if ($startTime === '') {
            $startTime = null;
        }
        if ($endTime === '') {
            $endTime = null;
        }

        $halfDay = (int)$option['is_half_day'] === 1 || $category === self::HALF_DAY;
        if (!$halfDay) {
            return array(
                'leave_category' => $category,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'start_time' => null,
                'end_time' => null,
                'days' => null
            );
        }

        if ($startTime === null || $endTime === null) {
            throw new InvalidArgumentException('Jam mulai dan jam selesai wajib diisi pada Cuti Setengah Hari', 422);
        }
        if (!self::isValidTime($startTime) || !self::isValidTime($endTime)) {
            throw new InvalidArgumentException('Format jam cuti tidak valid', 422);
        }
        if (strtotime($endTime) <= strtotime($startTime)) {
            throw new InvalidArgumentException('Jam selesai harus lebih besar dari jam mulai', 422);
        }

        return array(
            'leave_category' => $category,
            'start_date' => $startDate,
            'end_date' => $startDate,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'days' => 0.5
        );
    }

    private static function isValidDate($value)
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string)$value, $m)) {
            return false;
        }
        return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
    }

    private static function isValidTime($value)
    {
        return (bool)preg_match('/^([01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', (string)$value);
    }

    /** Cuti Tahunan/Cuti Setengah Hari atau kategori dengan deducts_quota=1 memotong kuota. */
    public static function deductsQuota($category, $companyId = null, PDO $pdo = null)
    {
        $deduct = in_array((string)$category, array(self::ANNUAL, self::HALF_DAY), true);
        $map = self::categoryMap($companyId, $pdo);
        $key = self::key($category);
        if (isset($map[$key])) {
            $deduct = $deduct || (int)$map[$key]['deducts_quota'] === 1;
        }
        return $deduct;
    }

    public static function isHalfDay($category, $companyId = null, PDO $pdo = null)
    {
        $map = self::categoryMap($companyId, $pdo);
        $key = self::key($category);
        if (isset($map[$key])) {
            return (int)$map[$key]['is_half_day'] === 1 || $map[$key]['label'] === self::HALF_DAY;
        }
        return (string)$category === self::HALF_DAY;
    }
}
