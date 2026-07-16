-- Cahier des charges §4.3 : remplace WorkerThread/BackgroundScheduler (Python) par une file
-- SQL consommée par un worker CLI invoqué en crontab.

CREATE TABLE task_queue (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    type         TEXT    NOT NULL,
    payload      TEXT    NOT NULL DEFAULT '{}',
    status       TEXT    NOT NULL DEFAULT 'waiting'
                 CHECK (status IN ('waiting', 'running', 'success', 'failed', 'cancelled')),
    progress     INTEGER NOT NULL DEFAULT 0,
    message      TEXT,
    user_id      INTEGER,
    created_at   TEXT    NOT NULL,
    started_at   TEXT,
    finished_at  TEXT
);

CREATE INDEX idx_task_queue_status ON task_queue (status);
