-- Run this ONLY if you already have the library_system database and want to keep your data.
-- (A fresh import of the new schema.sql already includes the users table.)
USE library_system;
CREATE TABLE IF NOT EXISTS users (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username      VARCHAR(40)  NOT NULL UNIQUE,
  full_name     VARCHAR(100) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,                  -- never the real password, only a one-way hash
  role          ENUM('superadmin','librarian') NOT NULL DEFAULT 'librarian',
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  -- the database itself guarantees there can only ever be ONE super admin
  super_flag    TINYINT GENERATED ALWAYS AS (IF(role = 'superadmin', 1, NULL)) VIRTUAL,
  UNIQUE KEY one_super_admin (super_flag)
);
