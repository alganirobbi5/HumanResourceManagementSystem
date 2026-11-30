<?php

require_once __DIR__ . '/../common/Config.php';

class EmployeeLeaveQuotaService
{
    private $pdo;

    public function __construct(PDO $pdo = null)
    {
        require_once __DIR__ . '/../common/DBConnection.php';
        $this->pdo = $pdo ?: DBConnection::pdo();
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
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

    /** Ringkasan kuota karyawan: employee_leaves adalah sumber utama. */
    public function summary($employeeId, $username = null, $fullName = null)
    {
        $employeeId = (int)$employeeId;
        $year = (int)Config::companyNow()->format('Y');

        $employee = $this->pdo->prepare('SELECT first_name, last_name FROM employees WHERE id = ? LIMIT 1');
        $employee->execute(array($employeeId));
        $row = $employee->fetch(PDO::FETCH_ASSOC);
        if ($fullName === null || trim((string)$fullName) === '') {
            $fullName = $row ? trim((string)$row['first_name'] . ' ' . (string)$row['last_name']) : '';
        }

        $total = null;
        $remaining = null;
        if ($this->hasTable('employee_leaves')) {
            $totalColumn = $this->hasColumn('employee_leaves', 'total_leave_yearly')
                ? 'total_leave_yearly'
                : ($this->hasColumn('employee_leaves', 'total_leave_yarly') ? 'total_leave_yarly' : null);
            $remainingColumn = $this->hasColumn('employee_leaves', 'remaining_leave')
                ? 'remaining_leave'
                : ($this->hasColumn('employee_leaves', 'remaining_leav') ? 'remaining_leav' : null);
            if ($totalColumn !== null && $remainingColumn !== null) {
                $stmt = $this->pdo->prepare(
                    'SELECT ' . $totalColumn . ' AS total, ' . $remainingColumn . ' AS remaining
                     FROM employee_leaves WHERE employee_id = ? LIMIT 1'
                );
                $stmt->execute(array($employeeId));
                $legacy = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($legacy) {
                    $total = (float)$legacy['total'];
                    $remaining = (float)$legacy['remaining'];
                }
            }
        }

        $balanceTotal = null;
        $balanceUsed = null;
        if ($this->hasTable('leave_balances')) {
            $stmt = $this->pdo->prepare(
                'SELECT entitled_days, used_days FROM leave_balances
                 WHERE employee_id = ? AND leave_type = ? AND entitlement_year = ? LIMIT 1'
            );
            $stmt->execute(array($employeeId, Config::LEAVE_TYPE_DEFAULT, $year));
            $balance = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($balance) {
                $balanceTotal = (float)$balance['entitled_days'];
                $balanceUsed = (float)$balance['used_days'];
            }
        }

        if ($remaining === null) {
            $remaining = $balanceTotal !== null ? $balanceTotal - (float)$balanceUsed : 0.0;
        }
        if ($total === null) {
            $total = $balanceTotal !== null ? $balanceTotal : 0.0;
        }
        $used = max(0.0, $total - $remaining);

        return array(
            'employee_id' => $employeeId,
            'username' => $username,
            'full_name' => $fullName,
            'remaining_leave' => (float)$remaining,
            'total_leave_yearly' => (float)$total,
            'used_leave' => (float)$used
        );
    }
}
