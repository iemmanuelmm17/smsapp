-- FTS5 external-content indexes, maintained transactionally by triggers.
CREATE VIRTUAL TABLE IF NOT EXISTS message_search USING fts5(
    text, from_num, to_num,
    content='messages', content_rowid='id',
    tokenize='unicode61'
);

CREATE TRIGGER IF NOT EXISTS messages_search_insert AFTER INSERT ON messages BEGIN
    INSERT INTO message_search(rowid, text, from_num, to_num)
    VALUES (new.id, new.text, new.from_num, new.to_num);
END;

CREATE TRIGGER IF NOT EXISTS messages_search_delete AFTER DELETE ON messages BEGIN
    INSERT INTO message_search(message_search, rowid, text, from_num, to_num)
    VALUES ('delete', old.id, old.text, old.from_num, old.to_num);
END;

CREATE TRIGGER IF NOT EXISTS messages_search_update AFTER UPDATE OF text, from_num, to_num ON messages BEGIN
    INSERT INTO message_search(message_search, rowid, text, from_num, to_num)
    VALUES ('delete', old.id, old.text, old.from_num, old.to_num);
    INSERT INTO message_search(rowid, text, from_num, to_num)
    VALUES (new.id, new.text, new.from_num, new.to_num);
END;

CREATE VIRTUAL TABLE IF NOT EXISTS contact_search USING fts5(
    owner_user_id UNINDEXED, full_name, phone_numbers, company, notes, tags,
    content='contacts_cache', content_rowid='id',
    tokenize='unicode61'
);

CREATE TRIGGER IF NOT EXISTS contacts_search_insert AFTER INSERT ON contacts_cache BEGIN
    INSERT INTO contact_search(rowid, owner_user_id, full_name, phone_numbers, company, notes, tags)
    VALUES (new.id, coalesce(new.owner_user_id, 0), new.full_name, new.phone_numbers, new.company, new.notes, new.tags);
END;

CREATE TRIGGER IF NOT EXISTS contacts_search_delete AFTER DELETE ON contacts_cache BEGIN
    INSERT INTO contact_search(contact_search, rowid, owner_user_id, full_name, phone_numbers, company, notes, tags)
    VALUES ('delete', old.id, coalesce(old.owner_user_id, 0), old.full_name, old.phone_numbers, old.company, old.notes, old.tags);
END;

CREATE TRIGGER IF NOT EXISTS contacts_search_update AFTER UPDATE OF owner_user_id, full_name, phone_numbers, company, notes, tags ON contacts_cache BEGIN
    INSERT INTO contact_search(contact_search, rowid, owner_user_id, full_name, phone_numbers, company, notes, tags)
    VALUES ('delete', old.id, coalesce(old.owner_user_id, 0), old.full_name, old.phone_numbers, old.company, old.notes, old.tags);
    INSERT INTO contact_search(rowid, owner_user_id, full_name, phone_numbers, company, notes, tags)
    VALUES (new.id, coalesce(new.owner_user_id, 0), new.full_name, new.phone_numbers, new.company, new.notes, new.tags);
END;
