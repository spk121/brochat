-- Bumped whenever a user's password changes. A session remembers the epoch
-- it logged in under and is ended when they no longer match, so changing
-- or resetting a password logs out every other device.
ALTER TABLE users ADD COLUMN session_epoch INTEGER NOT NULL DEFAULT 0;
