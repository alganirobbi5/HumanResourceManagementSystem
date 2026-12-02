<?php

require_once __DIR__ . '/DBConnection.php';

class AttendanceSchema
{
    const EMPLOYEE_TABLE = 'attendances';
    const ADMIN_TABLE = 'admin_attendances';

    private static $secondColumns = array(
        'second_clock_in' => 'DATETIME NULL',
        'second_selfie_path' => 'VARCHAR(255) NULL',
        'second_selfie_mime_type' => 'VARCHAR(100) NULL',
        'second_latitude' => 'DECIMAL(10,7) NULL',
        'second_longitude' => 'DECIMAL(10,7) NULL',
        'second_location_name' => 'VARCHAR(255) NULL',
    );

    public static function secondColumnDefinitions()
    {
        return self::$secondColumns;
    }

    public static function hasColumn($table, $column, $pdo = null)
    {
        if ($table !== self::EMPLOYEE_TABLE && $table !== self::ADMIN_TABLE) {
            return false;
        }
        $pdo = $pdo ?: DBConnection::pdo();
        try {
            $stmt = $pdo->query('SHOW COLUMNS FROM `' . $table . '` LIKE \'' . $column . '\'');
            return $stmt && $stmt->fetch() !== false;
        } catch (PDOException $e) {
            return false;
        }
    }

    public static function availableSecondColumns($table = self::EMPLOYEE_TABLE, $pdo = null)
    {
        $pdo = $pdo ?: DBConnection::pdo();
        $columns = array();
        foreach (array_keys(self::$secondColumns) as $column) {
            if (self::hasColumn($table, $column, $pdo)) {
                $columns[] = $column;
            }
        }
        return $columns;
    }

    public static function ensureSecondColumns($table = self::EMPLOYEE_TABLE, $pdo = null)
    {
        $pdo = $pdo ?: DBConnection::pdo();
        if ($table !== self::EMPLOYEE_TABLE && $table !== self::ADMIN_TABLE) {
            return array();
        }
        $added = array();
        foreach (self::$secondColumns as $column => $definition) {
            if (self::hasColumn($table, $column, $pdo)) {
                continue;
            }
            try {
                $pdo->exec('ALTER TABLE `' . $table . '` ADD COLUMN `' . $column . '` ' . $definition);
                $added[] = $column;
            } catch (PDOException $e) {
                error_log('[AttendanceSchema] gagal menambah ' . $table . '.' . $column . ': ' . $e->getMessage());
            }
        }
        return $added;
    }
}
