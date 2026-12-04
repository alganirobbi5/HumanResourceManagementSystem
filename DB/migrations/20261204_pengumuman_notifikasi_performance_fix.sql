-- Perbaikan performa pengumuman & notifikasi.
-- Aman dijalankan berulang kali (idempotent).

CREATE TABLE IF NOT EXISTS notice_targets (
    id INT(11) NOT NULL AUTO_INCREMENT,
    notice_id INT(11) NOT NULL,
    employee_id INT(11) NOT NULL,
    user_id INT(11) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_notice_target_emp (notice_id, employee_id),
    KEY idx_notice_targets_emp (employee_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP PROCEDURE IF EXISTS hris_add_index_if_missing;
DELIMITER //
CREATE PROCEDURE hris_add_index_if_missing(
    IN p_table VARCHAR(64),
    IN p_index VARCHAR(64),
    IN p_column VARCHAR(64),
    IN p_columns VARCHAR(255)
)
BEGIN
    IF EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = p_table
          AND COLUMN_NAME = p_column
    ) AND NOT EXISTS (
        SELECT 1 FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = p_table
          AND INDEX_NAME = p_index
    ) THEN
        SET @sql = CONCAT('ALTER TABLE `', p_table, '` ADD INDEX `', p_index, '` (', p_columns, ')');
        PREPARE stmt FROM @sql;
        EXECUTE stmt;
        DEALLOCATE PREPARE stmt;
    END IF;
END//
DELIMITER ;

CALL hris_add_index_if_missing('notices', 'idx_notices_company_id', 'company_id', '`company_id`');
CALL hris_add_index_if_missing('notices', 'idx_notices_target_type', 'target_type', '`target_type`');
CALL hris_add_index_if_missing('notices', 'idx_notices_target_division', 'target_division_id', '`target_division_id`');
CALL hris_add_index_if_missing('notices', 'idx_notices_announcement_number', 'announcement_number', '`announcement_number`');
CALL hris_add_index_if_missing('notice_targets', 'idx_notice_targets_user', 'user_id', '`user_id`');
CALL hris_add_index_if_missing('notifications', 'idx_notifications_recipient_id', 'recipient_user_id', '`recipient_user_id`, `id` DESC');

DROP PROCEDURE IF EXISTS hris_add_index_if_missing;

CREATE TABLE IF NOT EXISTS hris_entity_attachments (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    entity_type VARCHAR(40) NOT NULL,
    entity_id INT NOT NULL,
    file_name VARCHAR(255) NOT NULL,
    file_path VARCHAR(500) NOT NULL,
    file_mime VARCHAR(120) NULL,
    created_at DATETIME NULL,
    KEY idx_hris_entity_attachment (entity_type, entity_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
