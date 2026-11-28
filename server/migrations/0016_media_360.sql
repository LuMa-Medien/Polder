-- 360°-Aufnahmen (docs/KONZEPT-360.md): Projektion je Medium und Proxy-Verknüpfung (LRV → INSV).
-- Der Server wandelt 360°-Videos nicht um (Entscheidung des Auftraggebers): gestreamt wird das Original
-- bzw. das Proxy-Video der Kamera, gerendert wird im Browser bzw. in der App.

-- 1) Projektion: equirectangular | dual_fisheye | NULL (normales Foto/Video).
--    projection_source: metadata (Spherical-/GPano-Metadaten), camera (Kameraformat .insv/.insp/.lrv),
--    manual (PATCH /media/{id}); manuelle Angaben überschreibt die Erkennung nie.
--    projection_params: Parameter für Viewer und Vorschau (Linsenanordnung, Sichtfeld, Drehung, Ausschnitt, Stereo)
--    video_codec: Codec der ersten Videospur laut ffprobe (h264, hevc, …) für die Quellenwahl der Clients.
ALTER TABLE media
    ADD COLUMN projection        text  CHECK (projection IN ('equirectangular', 'dual_fisheye')),
    ADD COLUMN projection_source text  CHECK (projection_source IN ('metadata', 'camera', 'manual')),
    ADD COLUMN projection_params jsonb,
    ADD COLUMN video_codec       text;

-- 2) Neue Verknüpfung proxy_of: A = leichtes Proxy-Video der Kamera (LRV), B = Original (INSV).
--    A erscheint nicht in der Zeitleiste; Clients nutzen A als Streaming-Quelle für B.
ALTER TABLE media_links DROP CONSTRAINT media_links_kind_check;
ALTER TABLE media_links ADD CONSTRAINT media_links_kind_check
    CHECK (kind IN ('edited_from', 'raw_pair', 'motion_part', 'proxy_of'));

-- Zuordnung von LRV und Export zum Original über den Kamera-Dateinamen: Insta360 benennt Aufnahmen
-- <Präfix>_<YYYYMMDD>_<HHMMSS>_<Linse/Proxy>_<NNN>; der Schlüssel ohne Linsen-/Proxy-Ziffern („20250101_120000_001“)
-- ist für Original (_00_), Proxy (_01_/_11_) und Export (meist derselbe Name mit anderer Endung) gleich.
CREATE FUNCTION insta_capture_key(name text) RETURNS text LANGUAGE sql IMMUTABLE PARALLEL SAFE AS $$
    SELECT regexp_replace(substring(name FROM '[0-9]{8}_[0-9]{6}_[0-9]{2}_[0-9]{3}'), '_[0-9]{2}_([0-9]{3})$', '_\1')
$$;
CREATE INDEX media_sources_capture_key_idx ON media_sources (user_id, insta_capture_key(original_filename))
    WHERE insta_capture_key(original_filename) IS NOT NULL;
