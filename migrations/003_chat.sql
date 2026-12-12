-- The authors' chat room. One room; messages are kept like posts are.
CREATE TABLE chat_messages (
    id         INTEGER PRIMARY KEY,
    user_id    INTEGER NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    body       TEXT    NOT NULL,
    created_at TEXT    NOT NULL
);

CREATE INDEX chat_messages_user_time ON chat_messages (user_id, created_at);
