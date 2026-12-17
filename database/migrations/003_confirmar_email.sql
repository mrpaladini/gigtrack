-- GigTrack 2.2 — confirmação de e-mail no cadastro (quem confirma é liberado automaticamente)

-- Links de confirmação enviados por e-mail (valem 48 horas, uso único). Só o hash do token fica aqui.
CREATE TABLE IF NOT EXISTS email_verifications (
  token_hash CHAR(64)     NOT NULL,
  user_id    CHAR(36)     NOT NULL,
  email      VARCHAR(255) NOT NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at DATETIME     NOT NULL,
  used_at    DATETIME     NULL,
  PRIMARY KEY (token_hash),
  KEY idx_email_verifications_user (user_id),
  CONSTRAINT fk_email_verifications_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
