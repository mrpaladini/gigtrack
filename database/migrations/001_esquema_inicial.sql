-- GigTrack 2.0 — esquema MySQL (substitui o Supabase/PostgreSQL)
--
-- Compatível com MySQL 8.0+ e MariaDB 10.6+ (o MySQL da Hostinger).
-- Aplicado pelo comando `php bin/gigtrack.php migrar` (o container de homologação roda sozinho).
-- As regras de acesso que antes ficavam no RLS do Postgres agora ficam na API (api/lib/tabelas.php).
-- Datas e horas ficam em UTC.

CREATE TABLE IF NOT EXISTS users (
  id                 CHAR(36)     NOT NULL,
  email              VARCHAR(255) NOT NULL,
  password_hash      VARCHAR(255) NOT NULL,
  email_confirmed_at DATETIME     NULL,
  last_sign_in_at    DATETIME     NULL,
  created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Sessões de login (cookie HttpOnly). Guardamos só o hash do token.
CREATE TABLE IF NOT EXISTS sessions (
  token_hash   CHAR(64)     NOT NULL,
  user_id      CHAR(36)     NOT NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at   DATETIME     NOT NULL,
  ip           VARCHAR(45)  NOT NULL DEFAULT '',
  user_agent   VARCHAR(255) NOT NULL DEFAULT '',
  PRIMARY KEY (token_hash),
  KEY idx_sessions_user (user_id),
  KEY idx_sessions_expires (expires_at),
  CONSTRAINT fk_sessions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tentativas de login (limite contra força bruta)
CREATE TABLE IF NOT EXISTS login_attempts (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  ip         VARCHAR(45)  NOT NULL,
  email      VARCHAR(255) NOT NULL,
  ok         TINYINT(1)   NOT NULL DEFAULT 0,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_login_attempts_ip (ip, created_at),
  KEY idx_login_attempts_email (email, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS profiles (
  id                   CHAR(36)     NOT NULL,
  display_name         VARCHAR(120) NOT NULL DEFAULT '',
  must_change_password TINYINT(1)   NOT NULL DEFAULT 0,
  approved             TINYINT(1)   NOT NULL DEFAULT 0,
  approved_at          DATETIME     NULL,
  approved_by          CHAR(36)     NULL,
  created_at           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  CONSTRAINT fk_profiles_user FOREIGN KEY (id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_profiles_approved_by FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Grupo "admins" do site
CREATE TABLE IF NOT EXISTS app_admins (
  user_id    CHAR(36) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by CHAR(36) NULL,
  PRIMARY KEY (user_id),
  CONSTRAINT fk_app_admins_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_app_admins_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bands (
  id         CHAR(36)     NOT NULL,
  name       VARCHAR(200) NOT NULL,
  logo_path  VARCHAR(300) NULL,
  created_by CHAR(36)     NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  CONSTRAINT fk_bands_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS band_members (
  band_id   CHAR(36) NOT NULL,
  user_id   CHAR(36) NOT NULL,
  role      ENUM('owner','editor') NOT NULL DEFAULT 'editor',
  joined_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (band_id, user_id),
  KEY idx_band_members_user (user_id),
  CONSTRAINT fk_band_members_band FOREIGN KEY (band_id) REFERENCES bands(id) ON DELETE CASCADE,
  CONSTRAINT fk_band_members_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS band_invites (
  id         CHAR(36)    NOT NULL,
  band_id    CHAR(36)    NOT NULL,
  code       VARCHAR(12) NOT NULL,
  created_by CHAR(36)    NULL,
  created_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_band_invites_code (code),
  CONSTRAINT fk_band_invites_band FOREIGN KEY (band_id) REFERENCES bands(id) ON DELETE CASCADE,
  CONSTRAINT fk_band_invites_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS songs (
  id               CHAR(36)      NOT NULL,
  band_id          CHAR(36)      NOT NULL,
  name             VARCHAR(300)  NOT NULL,
  artist           VARCHAR(300)  NOT NULL DEFAULT '',
  song_key         VARCHAR(20)   NOT NULL DEFAULT '',
  duration_sec     INT           NOT NULL DEFAULT 0,
  youtube_url      VARCHAR(1000) NOT NULL DEFAULT '',
  spotify_url      VARCHAR(1000) NOT NULL DEFAULT '',
  sheet_path       VARCHAR(300)  NULL,
  sheet_name       VARCHAR(300)  NULL,
  comment          TEXT          NULL,
  chord_sheet      MEDIUMTEXT    NULL,
  chord_key        VARCHAR(20)   NULL,
  chord_source_url VARCHAR(1000) NULL,
  chord_updated_at DATETIME      NULL,
  is_public        TINYINT(1)    NOT NULL DEFAULT 0,
  created_by       CHAR(36)      NULL,
  copied_from      CHAR(36)      NULL,
  created_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_songs_band (band_id),
  KEY idx_songs_public (is_public, name),
  CONSTRAINT fk_songs_band FOREIGN KEY (band_id) REFERENCES bands(id) ON DELETE CASCADE,
  CONSTRAINT fk_songs_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_songs_copied_from FOREIGN KEY (copied_from) REFERENCES songs(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS shows (
  id         CHAR(36)     NOT NULL,
  band_id    CHAR(36)     NOT NULL,
  name       VARCHAR(300) NOT NULL,
  venue      VARCHAR(300) NOT NULL DEFAULT '',
  show_date  DATE         NULL,
  notes      TEXT         NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_shows_band (band_id),
  CONSTRAINT fk_shows_band FOREIGN KEY (band_id) REFERENCES bands(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS show_songs (
  id       CHAR(36) NOT NULL,
  show_id  CHAR(36) NOT NULL,
  song_id  CHAR(36) NOT NULL,
  position INT      NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY idx_show_songs_show (show_id, position),
  KEY idx_show_songs_song (song_id),
  CONSTRAINT fk_show_songs_show FOREIGN KEY (show_id) REFERENCES shows(id) ON DELETE CASCADE,
  CONSTRAINT fk_show_songs_song FOREIGN KEY (song_id) REFERENCES songs(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
