-- Stops history and the security log being changed. Separate from 001 because some shared hosts do not allow triggers.
-- Security log entries may be deleted once they are a year old.
DELIMITER //
CREATE TRIGGER events_no_update BEFORE UPDATE ON events FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'events cannot be changed'//
CREATE TRIGGER events_no_delete BEFORE DELETE ON events FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'events cannot be deleted'//
CREATE TRIGGER audit_log_no_update BEFORE UPDATE ON audit_log FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_log cannot be changed'//
CREATE TRIGGER audit_log_keep_one_year BEFORE DELETE ON audit_log FOR EACH ROW
  IF OLD.created_at > UTC_TIMESTAMP() - INTERVAL 1 YEAR THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_log entries are kept for one year';
  END IF//
DELIMITER ;

INSERT INTO schema_migrations (version) VALUES ('002_protect_logs');
