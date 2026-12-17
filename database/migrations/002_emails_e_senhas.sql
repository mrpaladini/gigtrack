-- GigTrack 2.1 — e-mails do site e "esqueci minha senha"

-- Pedidos de redefinição de senha (o link vale 1 hora e só pode ser usado uma vez).
-- Guardamos só o hash do token que vai no e-mail.
CREATE TABLE IF NOT EXISTS password_resets (
  token_hash CHAR(64)    NOT NULL,
  user_id    CHAR(36)    NOT NULL,
  created_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at DATETIME    NOT NULL,
  used_at    DATETIME    NULL,
  ip         VARCHAR(45) NOT NULL DEFAULT '',
  PRIMARY KEY (token_hash),
  KEY idx_password_resets_user (user_id),
  CONSTRAINT fk_password_resets_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Registro dos e-mails enviados (para conferir na Administração / phpMyAdmin se algo não chegou)
CREATE TABLE IF NOT EXISTS email_log (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  to_addr    VARCHAR(255) NOT NULL,
  subject    VARCHAR(255) NOT NULL,
  kind       VARCHAR(40)  NOT NULL DEFAULT '',
  ok         TINYINT(1)   NOT NULL DEFAULT 0,
  error      VARCHAR(500) NOT NULL DEFAULT '',
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_email_log_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
