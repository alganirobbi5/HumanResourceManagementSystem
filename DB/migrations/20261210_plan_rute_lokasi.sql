-- Koordinat lokasi untuk Route Plan (diisi dari pemilih peta).
ALTER TABLE plan_rute
  ADD COLUMN latitude DECIMAL(10,7) NULL,
  ADD COLUMN longitude DECIMAL(10,7) NULL;
