-- Migrasi idempotent: tambah kolom lampiran pada chat_messages.
DROP PROCEDURE IF EXISTS hris_add_chat_message_attachments;
DELIMITER $$
CREATE PROCEDURE hris_add_chat_message_attachments()
BEGIN
  IF EXISTS (SELECT 1 FROM information_schema.tables
              WHERE table_schema = DATABASE() AND table_name = 'chat_messages') THEN
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                    WHERE table_schema = DATABASE() AND table_name = 'chat_messages' AND column_name = 'attachment_name') THEN
      ALTER TABLE `chat_messages` ADD COLUMN `attachment_name` VARCHAR(255) NULL DEFAULT NULL AFTER `message`;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                    WHERE table_schema = DATABASE() AND table_name = 'chat_messages' AND column_name = 'attachment_path') THEN
      ALTER TABLE `chat_messages` ADD COLUMN `attachment_path` VARCHAR(500) NULL DEFAULT NULL AFTER `attachment_name`;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                    WHERE table_schema = DATABASE() AND table_name = 'chat_messages' AND column_name = 'attachment_mime') THEN
      ALTER TABLE `chat_messages` ADD COLUMN `attachment_mime` VARCHAR(120) NULL DEFAULT NULL AFTER `attachment_path`;
    END IF;
  END IF;
END$$
DELIMITER ;
CALL hris_add_chat_message_attachments();
DROP PROCEDURE IF EXISTS hris_add_chat_message_attachments;
