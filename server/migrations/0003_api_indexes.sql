-- Indizes für API und Worker (Server-Kern)

-- Zeitleiste inkl. Papierkorb/Archiv (GET /media listet alles, neueste zuerst)
CREATE INDEX media_user_timeline_all_idx ON media (user_id, taken_at DESC, id DESC);

-- RAW+JPEG-Paare: gleicher Nutzer + gleicher Dateiname ohne Endung
CREATE INDEX media_sources_stem_idx ON media_sources
    (user_id, lower(regexp_replace(original_filename, '\.[^.]*$', '')));

-- Abgelaufene Uploads, Spool-Rückstau, Überwachung
CREATE INDEX uploads_expires_idx ON uploads (expires_at) WHERE state = 'open';
CREATE INDEX jobs_failed_idx ON jobs (finished_at) WHERE state = 'failed';
CREATE INDEX sessions_fcm_idx ON sessions (user_id) WHERE fcm_token IS NOT NULL AND revoked_at IS NULL;
