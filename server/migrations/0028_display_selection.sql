-- Display-Links: Auswahl der angezeigten Objekte, Kacheln je Seite und Rotation (docs/API.md „Dashboard-Displays:
-- Auswahl und Rotation“). Bestehende Links behalten ihr Verhalten (items NULL = alle Server, mit include_desktops auch
-- PCs, und alle Storage Boxen; per_page NULL = alles auf einer Seite).
--   items          Liste „device:<uuid>“ / „box:<Kennung>“ (Reihenfolge wie im Dashboard), NULL = alle
--   per_page       Kacheln je Seite (1…50), NULL = alle auf einer Seite
--   rotate_seconds Wechsel zur nächsten Seite nach so vielen Sekunden (5…3600)
ALTER TABLE dashboard_displays
    ADD COLUMN items          jsonb,
    ADD COLUMN per_page       smallint CHECK (per_page BETWEEN 1 AND 50),
    ADD COLUMN rotate_seconds integer  NOT NULL DEFAULT 30 CHECK (rotate_seconds BETWEEN 5 AND 3600),
    ADD COLUMN updated_at     timestamptz;
