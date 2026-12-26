-- One table for everything that is counted: topic and name say what, for example "mcp.search" and "success".
-- Days are UTC. IF NOT EXISTS and OR IGNORE, because two requests can come first at the same time.
CREATE TABLE IF NOT EXISTS counters
(
    topic TEXT    NOT NULL,
    name  TEXT    NOT NULL,
    day   TEXT    NOT NULL,
    value INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (topic, name, day)
);
INSERT OR IGNORE INTO opts (opt, val) VALUES ('counting since', strftime('%s', 'now'));
