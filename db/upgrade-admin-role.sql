use project;

-- For installations made before user.is_admin existed. See "Upgrading an existing installation" in README.md.
-- The zero default of updated_at is refused in strict mode.
set sql_mode = '';

-- One statement, so that duplicate e-mails leave the table as it was.
alter table user
  add column is_admin tinyint default 0 not null after is_test,
  add unique key user_email_unique (email);
