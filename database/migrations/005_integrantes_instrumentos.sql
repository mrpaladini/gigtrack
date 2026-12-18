-- GigTrack 2.4 — integrantes, instrumentos e escalação do show
--
-- instruments           cadastro de instrumentos/funções da banda (ex.: Guitarra base, Guitarra solo, Voz)
-- musicians             integrantes da banda (músicos; não precisam ter conta no GigTrack)
-- musician_instruments  quais instrumentos cada integrante toca (é o "match" usado no show)
-- show_lineup           escalação do show: quem faz o quê (ex.: Marcio → Guitarra base)
-- Tudo some junto com a banda. Apagar um integrante deixa a função do show "a definir".

CREATE TABLE IF NOT EXISTS instruments (
  id         CHAR(36)    NOT NULL,
  band_id    CHAR(36)    NOT NULL,
  name       VARCHAR(80) NOT NULL,
  created_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_instruments_band_name (band_id, name),
  CONSTRAINT fk_instruments_band FOREIGN KEY (band_id) REFERENCES bands(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS musicians (
  id         CHAR(36)     NOT NULL,
  band_id    CHAR(36)     NOT NULL,
  name       VARCHAR(120) NOT NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_musicians_band (band_id, name),
  CONSTRAINT fk_musicians_band FOREIGN KEY (band_id) REFERENCES bands(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS musician_instruments (
  musician_id   CHAR(36) NOT NULL,
  instrument_id CHAR(36) NOT NULL,
  PRIMARY KEY (musician_id, instrument_id),
  KEY idx_musician_instruments_instrument (instrument_id),
  CONSTRAINT fk_mi_musician FOREIGN KEY (musician_id) REFERENCES musicians(id) ON DELETE CASCADE,
  CONSTRAINT fk_mi_instrument FOREIGN KEY (instrument_id) REFERENCES instruments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS show_lineup (
  id            CHAR(36) NOT NULL,
  show_id       CHAR(36) NOT NULL,
  instrument_id CHAR(36) NOT NULL,
  musician_id   CHAR(36) NULL,
  position      INT      NOT NULL DEFAULT 0,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_show_lineup_show (show_id, position),
  KEY idx_show_lineup_instrument (instrument_id),
  KEY idx_show_lineup_musician (musician_id),
  CONSTRAINT fk_show_lineup_show FOREIGN KEY (show_id) REFERENCES shows(id) ON DELETE CASCADE,
  CONSTRAINT fk_show_lineup_instrument FOREIGN KEY (instrument_id) REFERENCES instruments(id) ON DELETE CASCADE,
  CONSTRAINT fk_show_lineup_musician FOREIGN KEY (musician_id) REFERENCES musicians(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
