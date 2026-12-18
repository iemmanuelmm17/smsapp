-- Only explicitly identified interactive sends receive attribution. Existing
-- jobs and automation stay NULL rather than guessing from their owner.
ALTER TABLE scheduled_messages ADD COLUMN initiated_by_user_id INTEGER REFERENCES users(id) ON DELETE SET NULL;
ALTER TABLE scheduled_messages ADD COLUMN initiated_by_username TEXT;
