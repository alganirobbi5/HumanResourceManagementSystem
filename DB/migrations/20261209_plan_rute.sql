-- Agenda / catatan Plan Rute per karyawan.
-- Karyawan hanya melihat miliknya; HR melihat seluruh agenda perusahaannya.
CREATE TABLE IF NOT EXISTS plan_rute (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  company_id INT NULL,
  user_id INT NOT NULL,
  employee_id INT NULL,
  judul VARCHAR(160) NOT NULL,
  tanggal DATE NOT NULL,
  alamat TEXT NOT NULL,
  created_by_name VARCHAR(120) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL DEFAULT NULL,
  KEY idx_plan_rute_user (user_id),
  KEY idx_plan_rute_company (company_id),
  KEY idx_plan_rute_tanggal (tanggal)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
