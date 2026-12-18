-- GigTrack 2.3 — comentário por música no setlist do show
-- Ex.: "Neste momento cumprimentar o público", "Troca de guitarrista".
-- Sai em negrito e vermelho no PDF impresso, para o vocalista ver na hora do show.

ALTER TABLE show_songs ADD COLUMN note VARCHAR(300) NULL AFTER position;
