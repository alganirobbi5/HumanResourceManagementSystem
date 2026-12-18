-- Tabel log pengajuan resign karyawan.
-- Endpoint src/api/resign_requests.php juga membuat tabel ini otomatis bila
-- belum ada, jadi migrasi ini bersifat dokumentasi/opsional untuk produksi.

CREATE TABLE IF NOT EXISTS resign_requests (
    id INT AUTO_INCREMENT PRIMARY KEY,
    employee_id INT NOT NULL,
    user_id INT NULL,
    company_id INT NULL,
    reason TEXT NULL,
    resign_date DATE NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    reviewed_by INT NULL,
    reviewed_at DATETIME NULL,
    review_note TEXT NULL,
    created_at DATETIME NULL,
    updated_at DATETIME NULL,
    KEY idx_resign_status (status),
    KEY idx_resign_employee (employee_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
