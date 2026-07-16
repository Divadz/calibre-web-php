-- Cahier des charges §5.2 : pas d'inscription publique, comptes créés par l'admin.
-- role = bitmask (App\Auth\Role). allowed_tags/denied_tags = JSON de tableaux de chaînes.

CREATE TABLE users (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    username      TEXT    NOT NULL UNIQUE,
    email         TEXT    UNIQUE,
    password_hash TEXT    NOT NULL,
    role          INTEGER NOT NULL DEFAULT 0,
    allowed_tags  TEXT    NOT NULL DEFAULT '[]',
    denied_tags   TEXT    NOT NULL DEFAULT '[]',
    locale        TEXT    NOT NULL DEFAULT 'fr',
    created_at    TEXT    NOT NULL,
    updated_at    TEXT    NOT NULL
);
