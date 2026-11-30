<?php

require_once __DIR__ . '/../common/DBConnection.php';
require_once __DIR__ . '/../common/Config.php';

class LeaveQuotaLogService
{
    private $pdo;

    public function __construct(PDO $pdo = null)
    {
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

    public function ensureTable()
    {
        if ($this->hasTable('leave_quota_logs')) {
            return;
        }
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS leave_quota_logs (
            id INT(11) NOT NULL AUTO_INCREMENT,
            company_id INT(11) NOT NULL,
            employee_id INT(11) NOT NULL,
            action_type ENUM("add","reduce") NOT NULL,
            days DECIMAL(6,1) NOT NULL,
            quota_before DECIMAL(6,1) NOT NULL DEFAULT 0,
            quota_after DECIMAL(6,1) NOT NULL DEFAULT 0,
            reason TEXT,
            created_by_name VARCHAR(120) DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_quota_logs_employee (employee_id),
            KEY idx_quota_logs_company (company_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }

    /**
     * Sisa kuota saat ini. Sumber dibekukan oleh pemanggil agar nilai
     * sebelum/sesudah diambil dari tabel yang sama.
     */
    public function snapshot($employeeId, $preferredSource = null, $year = null)
    {
        $year = $year ?: (int)Config::companyNow()->format('Y');
        if ($preferredSource !== 'employee_leaves' && $this->hasTable('leave_balances')) {
            $stmt = $this->pdo->prepare(
                'SELECT entitled_days, used_days FROM leave_balances
                 WHERE employee_id = ? AND leave_type = ? AND entitlement_year = ? LIMIT 1'
            );
            $stmt->execute(array((int)$employeeId, Config::LEAVE_TYPE_DEFAULT, $year));
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                return array(
                    'value' => (float)$row['entitled_days'] - (float)$row['used_days'],
                    'source' => 'balances',
                    'year' => $year
                );
            }
            if ($preferredSource === 'balances') {
                return array('value' => 0.0, 'source' => 'balances', 'year' => $year);
            }
        }
        if ($this->hasTable('employee_leaves')) {
            $column = $this->hasColumn('employee_leaves', 'remaining_leave')
                ? 'remaining_leave'
                : ($this->hasColumn('employee_leaves', 'remaining_leav') ? 'remaining_leav' : null);
            if ($column) {
                $stmt = $this->pdo->prepare('SELECT ' . $column . ' FROM employee_leaves WHERE employee_id = ? LIMIT 1');
                $stmt->execute(array((int)$employeeId));
                return array('value' => (float)$stmt->fetchColumn(), 'source' => 'employee_leaves', 'year' => $year);
            }
        }
        return array('value' => 0.0, 'source' => 'none', 'year' => $year);
    }

    public function resolveCompanyId($companyId, $employeeId)
    {
        if ($companyId !== null) {
            return (int)$companyId;
        }
        $stmt = $this->pdo->prepare('SELECT company_id FROM employees WHERE id = ? LIMIT 1');
        $stmt->execute(array((int)$employeeId));
        return (int)$stmt->fetchColumn();
    }

    public function record($companyId, $employeeId, $actionType, $days, array $before, array $after, $reason, $createdByName)
    {
        $this->ensureTable();
        $actionType = $actionType === 'reduce' ? 'reduce' : 'add';
        $stmt = $this->pdo->prepare(
            'INSERT INTO leave_quota_logs
                (company_id, employee_id, action_type, days, quota_before, quota_after, reason, created_by_name)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute(array(
            (int)$companyId,
            (int)$employeeId,
            $actionType,
            (float)$days,
            (float)$before['value'],
            (float)$after['value'],
            $reason !== '' ? mb_substr((string)$reason, 0, 1000) : null,
            mb_substr((string)$createdByName, 0, 120)
        ));
    }

    public function logs($isHr, $companyId, $employeeIdFilter = null, $limit = null)
    {
        $this->ensureTable();
        $sql = 'SELECT l.id, l.company_id, l.employee_id, l.action_type, l.days,
                       l.quota_before, l.quota_after, l.reason, l.created_by_name, l.created_at,
                       e.first_name, e.last_name, e.user_name,
                       CONCAT_WS(" ", e.first_name, e.last_name) AS employee_name
                FROM leave_quota_logs l
                LEFT JOIN employees e ON e.id = l.employee_id';
        $where = array();
        $params = array();
        if (!$isHr || $employeeIdFilter !== null) {
            $where[] = 'l.employee_id = ?';
            $params[] = (int)$employeeIdFilter;
        }
        if ($isHr && $companyId !== null) {
            $where[] = 'l.company_id = ?';
            $params[] = (int)$companyId;
        }
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY l.created_at DESC, l.id DESC';
        if ($limit !== null && $limit > 0) {
            $sql .= ' LIMIT ' . (int)$limit;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
