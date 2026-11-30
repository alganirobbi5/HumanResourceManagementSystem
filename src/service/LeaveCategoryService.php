<?php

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

    /** Validasi kategori, jam, dan tanggal; mengembalikan nilai siap simpan. */
    public static function normalize($category, $startDate, $endDate, $startTime = null, $endTime = null)
    {
        $category = trim((string)$category);
        if ($category === '') {
            $category = self::ANNUAL;
        }
        if (!in_array($category, self::categories(), true)) {
            throw new InvalidArgumentException('Kategori cuti tidak valid', 422);
        }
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

        if ($category !== self::HALF_DAY) {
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

    /** Hanya Cuti Tahunan dan Cuti Setengah Hari yang memotong kuota. */
    public static function deductsQuota($category)
    {
        return in_array((string)$category, array(self::ANNUAL, self::HALF_DAY), true);
    }
}
