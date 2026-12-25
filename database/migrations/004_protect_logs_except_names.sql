-- History still cannot be changed or deleted, with one exception: a name may be replaced with "Removed person".
-- Only backend/people.php sets @ims_remove_person. Everything else in the row must stay the same.
DROP TRIGGER IF EXISTS events_no_update;
DELIMITER //
CREATE TRIGGER events_no_update BEFORE UPDATE ON events FOR EACH ROW
  IF @ims_remove_person IS NULL
    OR NOT (NEW.id <=> OLD.id AND NEW.asset_id <=> OLD.asset_id AND NEW.supply_stock_id <=> OLD.supply_stock_id AND NEW.license_id <=> OLD.license_id
      AND NEW.event_type <=> OLD.event_type AND NEW.employee_id <=> OLD.employee_id AND NEW.site_id <=> OLD.site_id AND NEW.asset_status <=> OLD.asset_status
      AND NEW.quantity_before <=> OLD.quantity_before AND NEW.quantity_after <=> OLD.quantity_after AND NEW.account_id <=> OLD.account_id AND NEW.created_at <=> OLD.created_at)
    OR (BINARY NEW.detail <> BINARY OLD.detail AND NEW.detail NOT LIKE '%Removed person%')
    OR (BINARY NEW.actor_name <> BINARY OLD.actor_name AND NEW.actor_name <> 'Removed person') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'events cannot be changed';
  END IF//
DELIMITER ;

INSERT INTO schema_migrations (version) VALUES ('004_protect_logs_except_names');
