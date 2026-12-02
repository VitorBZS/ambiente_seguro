-- ============================================================
-- Migrate v7 — Ambiente Seguro
-- Adaptação MÍNIMA de schema para importar o corpus experimental
-- (corpus_chunks.jsonl) SEM descartar metadados existentes.
--
-- Motivação:
--  - O campo `section_or_page` do corpus pode chegar a ~139 caracteres,
--    mas `document_chunks.section` era VARCHAR(100).
--  - O corpus traz metadados que ainda não eram armazenados
--    (`retrieved_at`, `content_basis`, `experimental_status`,
--     `external_rights_status`, `external_rights_evidence`).
--
-- Segurança:
--  - Apenas alarga uma coluna existente e adiciona colunas novas NULAS.
--  - Não apaga nem altera dados existentes (sem DROP/TRUNCATE/UPDATE).
--  - Idempotente (pode ser reaplicada).
-- ============================================================

-- 1. Alarga `section` para acomodar `section_or_page` do corpus.
ALTER TABLE `document_chunks`
    MODIFY COLUMN `section` VARCHAR(255) NOT NULL;

-- 2. Preserva os metadados adicionais do corpus por chunk.
ALTER TABLE `document_chunks`
    ADD COLUMN IF NOT EXISTS `retrieved_at` VARCHAR(32) NULL AFTER `status`,
    ADD COLUMN IF NOT EXISTS `content_basis` TEXT NULL AFTER `retrieved_at`,
    ADD COLUMN IF NOT EXISTS `experimental_status` VARCHAR(64) NULL AFTER `content_basis`,
    ADD COLUMN IF NOT EXISTS `external_rights_status` TEXT NULL AFTER `experimental_status`,
    ADD COLUMN IF NOT EXISTS `external_rights_evidence` TEXT NULL AFTER `external_rights_status`;
