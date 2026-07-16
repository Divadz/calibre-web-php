-- Cahier des charges §7.3 : token d'authentification unique par utilisateur, intégré dans
-- l'URL configurée sur l'appareil Kobo (/kobo/{token}/v1/...), pas de login/mot de passe
-- sur l'appareil lui-même.
ALTER TABLE users ADD COLUMN kobo_sync_token TEXT;
CREATE UNIQUE INDEX idx_users_kobo_sync_token ON users (kobo_sync_token) WHERE kobo_sync_token IS NOT NULL;
