-- Deskripsi plan dan jejak alasan perubahan.
ALTER TABLE plan_rute
  ADD COLUMN deskripsi TEXT NULL,
  ADD COLUMN edit_reason TEXT NULL,
  ADD COLUMN edited_at DATETIME NULL;
