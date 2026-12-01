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

    public function ensureActionType()
    {
        $this->ensureTable();
        try {
            $stmt = $this->pdo->query("SHOW COLUMNS FROM leave_quota_logs LIKE 'action_type'");
            $column = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
            if ($column && isset($column['Type']) && strpos(strtolower((string)$column['Type']), 'deduct') === false) {
                $this->pdo->exec('ALTER TABLE leave_quota_logs MODIFY action_type ENUM("add", "deduct", "reduce") NOT NULL');
            }
        } catch (PDOException $e) {
        }
    }

    private function normalizeActionType($actionType)
    {
        $actionType = strtolower(trim((string)$actionType));
        return in_array($actionType, array('deduct', 'reduce'), true) ? 'deduct' : 'add';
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
        $this->ensureActionType();
        $actionType = $this->normalizeActionType($actionType);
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
        $this->ensureActionType();
        $columns = 'l.id, l.company_id, l.employee_id, l.action_type, l.days,
                    l.quota_before, l.quota_after, l.reason, l.created_by_name, l.created_at,
                    e.first_name, e.last_name, e.user_name,
                    CONCAT_WS(" ", e.first_name, e.last_name) AS employee_name';
        $columns .= $this->hasColumn('employees', 'nik') ? ', e.nik AS nik' : ', NULL AS nik';
        $join = '';
        if ($this->hasTable('divisions')) {
            $columns .= ', dv.name AS division_name';
            $join = ' LEFT JOIN divisions dv ON dv.id = e.division_id';
        } else {
            $columns .= ', NULL AS division_name';
        }
        $sql = 'SELECT ' . $columns . '
                 FROM leave_quota_logs l
                 LEFT JOIN employees e ON e.id = l.employee_id' . $join;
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
        $logs = array();
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $name = trim((string)$row['employee_name']);
            if ($name === '') {
                $name = trim((string)$row['user_name']);
            }
            $actionType = $this->normalizeActionType($row['action_type']);
            $logs[] = array(
                'id' => (int)$row['id'],
                'company_id' => (int)$row['company_id'],
                'employee_id' => (int)$row['employee_id'],
                'employee_name' => $name,
                'nik' => (string)$row['nik'],
                'division_name' => (string)$row['division_name'],
                'action_type' => $actionType,
                'type' => $actionType,
                'days_changed' => (float)$row['days'],
                'days' => (float)$row['days'],
                'quota_before' => (float)$row['quota_before'],
                'quota_after' => (float)$row['quota_after'],
                'reason' => $row['reason'],
                'created_by_name' => (string)$row['created_by_name'],
                'created_at' => $row['created_at']
            );
        }
        return $logs;
    }
}
