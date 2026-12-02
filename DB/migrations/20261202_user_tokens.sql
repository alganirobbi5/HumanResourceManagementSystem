-- Migrasi idempotent: token sesi per perangkat.
DROP PROCEDURE IF EXISTS hris_ensure_user_tokens;
DELIMITER $$
CREATE PROCEDURE hris_ensure_user_tokens()
BEGIN
  IF NOT EXISTS (SELECT 1 FROM information_schema.tables
                  WHERE table_schema = DATABASE() AND table_name = 'user_tokens') THEN
    CREATE TABLE `user_tokens` (
      `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
      `user_id` INT NOT NULL,
      `token` VARCHAR(64) NOT NULL,
      `device_label` VARCHAR(120) NULL DEFAULT NULL,
      `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      `last_used_at` DATETIME NULL DEFAULT NULL,
      `expires_at` DATETIME NULL DEFAULT NULL,
      `revoked_at` DATETIME NULL DEFAULT NULL,
      UNIQUE KEY `uq_user_tokens_token` (`token`),
      KEY `idx_user_tokens_user` (`user_id`),
      KEY `idx_user_tokens_active` (`revoked_at`, `expires_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
  END IF;
END$$
DELIMITER ;
CALL hris_ensure_user_tokens();
DROP PROCEDURE IF EXISTS hris_ensure_user_tokens;

INSERT INTO user_tokens (user_id, token, device_label, created_at, last_used_at, expires_at, revoked_at)
SELECT u.id, u.api_token, 'legacy', NOW(), NOW(), DATE_ADD(NOW(), INTERVAL 90 DAY), NULL
FROM users u
LEFT JOIN user_tokens ut ON ut.token = u.api_token
WHERE u.api_token IS NOT NULL
  AND u.api_token <> ''
  AND u.is_active = 1
  AND ut.id IS NULL;
