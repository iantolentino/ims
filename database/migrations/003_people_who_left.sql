-- People who left the company, and people whose name was removed a year later.
-- The row stays, because assets and history refer to it.
ALTER TABLE employees
  ADD COLUMN left_on DATE NULL COMMENT 'Last day at the company. Set by a super administrator',
  ADD COLUMN left_reason VARCHAR(20) NULL COMMENT 'Sensitive: shown to super administrators only, and cleared when the name is removed',
  ADD COLUMN removed_at DATETIME NULL COMMENT 'When the name was replaced with Removed person',
  ADD CONSTRAINT ck_employees_left CHECK ((left_on IS NULL) = (left_reason IS NULL) AND (left_reason IS NULL OR left_reason IN ('Resigned','AWOL','Terminated')));

ALTER TABLE accounts
  ADD COLUMN removed_at DATETIME NULL COMMENT 'When the name and username were replaced';

INSERT INTO schema_migrations (version) VALUES ('003_people_who_left');
