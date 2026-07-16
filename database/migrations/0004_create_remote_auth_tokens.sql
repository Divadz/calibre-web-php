-- Cahier des charges §5.2 : Magic Link, connexion d'un appareil (liseuse) sans saisie de
-- mot de passe, en confirmant depuis un appareil déjà connecté.

CREATE TABLE remote_auth_tokens (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    token      TEXT    NOT NULL UNIQUE,
    user_id    INTEGER REFERENCES users (id) ON DELETE CASCADE,
    verified   INTEGER NOT NULL DEFAULT 0,
    expires_at TEXT    NOT NULL,
    created_at TEXT    NOT NULL
);
