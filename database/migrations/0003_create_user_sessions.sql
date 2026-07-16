-- Cahier des charges §5.2 : permet la révocation de session et la limite de sessions
-- concurrentes. session_key est le sélecteur stocké en cookie ; random est le secret de
-- vérification (jamais stocké en clair ailleurs que dans ce cookie signé côté client).

CREATE TABLE user_sessions (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id      INTEGER NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    session_key  TEXT    NOT NULL UNIQUE,
    random_hash  TEXT    NOT NULL,
    ip_fingerprint TEXT,
    expires_at   TEXT    NOT NULL,
    created_at   TEXT    NOT NULL
);

CREATE INDEX idx_user_sessions_user_id ON user_sessions (user_id);
