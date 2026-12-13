-- AutoWebix backend schema (MySQL 5.7+ / MariaDB)
-- install.php creates these tables automatically; this file is for manual import if preferred.

CREATE TABLE IF NOT EXISTS users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  email VARCHAR(190) NOT NULL UNIQUE,
  phone VARCHAR(40) DEFAULT '',
  company VARCHAR(120) DEFAULT '',
  city VARCHAR(80) DEFAULT '',
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('client','admin') NOT NULL DEFAULT 'client',
  google_sub VARCHAR(255) DEFAULT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'active',
  email_verified TINYINT(1) NOT NULL DEFAULT 0,
  verify_token_hash VARCHAR(64) DEFAULT NULL,
  verify_expires_at DATETIME DEFAULT NULL,
  verify_sent_at DATETIME DEFAULT NULL,
  session_version INT UNSIGNED NOT NULL DEFAULT 0,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY idx_users_google_sub (google_sub)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS leads (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  email VARCHAR(190) NOT NULL,
  phone VARCHAR(40) DEFAULT '',
  service VARCHAR(120) DEFAULT '',
  message TEXT,
  source VARCHAR(60) DEFAULT 'contact',
  status ENUM('New','Contacted','Qualified','Closed') NOT NULL DEFAULT 'New',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_leads_status (status),
  INDEX idx_leads_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS subscribers (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  email VARCHAR(190) NOT NULL UNIQUE,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS projects (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  title VARCHAR(190) NOT NULL,
  service VARCHAR(120) DEFAULT '',
  status VARCHAR(40) NOT NULL DEFAULT 'In Progress',
  progress TINYINT UNSIGNED NOT NULL DEFAULT 0,
  summary TEXT,
  deadline DATE DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_projects_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS invoices (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  project_id INT UNSIGNED DEFAULT NULL,
  title VARCHAR(190) DEFAULT '',
  amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  status ENUM('paid','pending') NOT NULL DEFAULT 'pending',
  due_date DATE DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_invoices_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_invoices_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS messages (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  sender ENUM('client','team') NOT NULL DEFAULT 'client',
  subject VARCHAR(190) DEFAULT '',
  body TEXT NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT '',
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  attachment_name VARCHAR(190) NOT NULL DEFAULT '',
  attachment_file VARCHAR(80) NOT NULL DEFAULT '',
  attachment_size INT UNSIGNED NOT NULL DEFAULT 0,
  attachment_mime VARCHAR(80) NOT NULL DEFAULT '',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_messages_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS client_notes (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  body TEXT NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_notes_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lead_replies (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  lead_id INT UNSIGNED NOT NULL,
  body TEXT NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_replies_lead FOREIGN KEY (lead_id) REFERENCES leads(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS settings (
  k VARCHAR(80) PRIMARY KEY,
  v TEXT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS password_resets (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  code_hash VARCHAR(255) NOT NULL,
  token_hash VARCHAR(64) DEFAULT NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_resets_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS login_attempts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  email VARCHAR(190) NOT NULL,
  ip VARCHAR(64) NOT NULL,
  attempted_at INT UNSIGNED NOT NULL,
  INDEX idx_login_attempts_email_ip (email, ip, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS rate_limits (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  bucket_key CHAR(64) NOT NULL,
  hit_at INT UNSIGNED NOT NULL,
  INDEX idx_rate_limits_key (bucket_key, hit_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS push_subscriptions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  role ENUM('client','admin') NOT NULL DEFAULT 'client',
  endpoint VARCHAR(768) NOT NULL,
  p256dh VARCHAR(255) NOT NULL,
  auth VARCHAR(255) NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY idx_push_endpoint (endpoint),
  INDEX idx_push_subs_user (user_id),
  CONSTRAINT fk_push_subs_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS push_prefs (
  user_id INT UNSIGNED PRIMARY KEY,
  push_enabled TINYINT(1) NOT NULL DEFAULT 1,
  sound TINYINT(1) NOT NULL DEFAULT 1,
  vibrate TINYINT(1) NOT NULL DEFAULT 1,
  CONSTRAINT fk_push_prefs_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Existing installs: push tables are created automatically on first push
-- request (rs_push_ensure_schema), and VAPID keys are generated into the
-- settings table automatically. install.php also writes vapid_* keys into
-- config.php on fresh installs.

-- Existing installs (pre-Google): the backend adds google_sub/status automatically
-- on first Google sign-in (rs_ensure_auth_columns). Manual equivalent:
--   ALTER TABLE users ADD COLUMN google_sub VARCHAR(255) DEFAULT NULL;
--   ALTER TABLE users ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'active';
--   CREATE UNIQUE INDEX idx_users_google_sub ON users (google_sub);

-- Existing installs: email verification + session revocation columns are added
-- automatically (rs_ensure_auth_columns); pre-existing users are marked verified.
-- Manual equivalents:
--   ALTER TABLE users ADD COLUMN email_verified TINYINT(1) NOT NULL DEFAULT 0;
--   UPDATE users SET email_verified = 1;
--   ALTER TABLE users ADD COLUMN verify_token_hash VARCHAR(64) DEFAULT NULL;
--   ALTER TABLE users ADD COLUMN verify_expires_at DATETIME DEFAULT NULL;
--   ALTER TABLE users ADD COLUMN verify_sent_at DATETIME DEFAULT NULL;
--   ALTER TABLE users ADD COLUMN session_version INT UNSIGNED NOT NULL DEFAULT 0;
--   ALTER TABLE password_resets ADD COLUMN token_hash VARCHAR(64) DEFAULT NULL;

-- Existing installs: the backend adds company/city, projects.deadline/updated_at,
-- messages.status, client_notes and lead_replies automatically on first
-- data-flow request (rs_ensure_dataflow_schema). Manual equivalents:
--   ALTER TABLE users ADD COLUMN company VARCHAR(120) DEFAULT '';
--   ALTER TABLE users ADD COLUMN city VARCHAR(80) DEFAULT '';
--   ALTER TABLE projects ADD COLUMN deadline DATE DEFAULT NULL;
--   ALTER TABLE projects ADD COLUMN updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP;
--   ALTER TABLE messages ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT '';
