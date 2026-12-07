-- =====================================================================
-- 097_balcao_virtual_pagamentos — Balcão Virtual com pagamento pela Faturação GesGov (07/12/2026)
-- =====================================================================
-- CORE: idêntico em todos os sites (idempotente, só acrescenta).
--
--   * balcao_documentos — o que o freguês pode pedir no Balcão Virtual (gerido pela junta no backoffice).
--     Cada documento é gratuito (taxa_codigo NULL) ou tem uma taxa ESCOLHIDA da tabela de taxas da Faturação
--     (GET /api/v1/taxas): o preço e o IVA vivem só na Faturação; aqui fica uma cópia para mostrar.
--   * balcao_config — ligação à Faturação (endereço e chave da API da junta). Só a GesGov mexe (isGesGov).
--     O interruptor do Balcão Virtual continua em tema_config.balcao_virtual_ativo (0 por omissão).
--   * requerimentos — o documento pedido, o NIF, o valor e o estado do pagamento (pedido de cobrança na Faturação).
--     O estado do pagamento nunca muda por um aviso: o site confirma sempre com GET /api/v1/pedidos/{id}.
-- =====================================================================

CREATE TABLE IF NOT EXISTS balcao_documentos (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    nome            VARCHAR(150) NOT NULL,
    descricao       TEXT NULL,
    requisitos      TEXT NULL,
    prazo_estimado  VARCHAR(100) NULL,
    taxa_codigo     VARCHAR(30) NULL,
    taxa_designacao VARCHAR(255) NULL,
    taxa_valor      DECIMAL(10,2) NULL,
    ordem           INT NOT NULL DEFAULT 0,
    ativo           TINYINT(1) NOT NULL DEFAULT 1,
    criado_em       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em   TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS balcao_config (
    chave         VARCHAR(60) NOT NULL PRIMARY KEY,
    valor         TEXT NULL,
    atualizado_em TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

SET @t := 'requerimentos';

SET @c := 'documento_balcao_id';
SET @sql := IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = @t AND column_name = @c) = 0,
    'ALTER TABLE requerimentos ADD COLUMN documento_balcao_id INT NULL', 'SELECT 1');
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := 'nif';
SET @sql := IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = @t AND column_name = @c) = 0,
    'ALTER TABLE requerimentos ADD COLUMN nif VARCHAR(20) NULL', 'SELECT 1');
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := 'valor';
SET @sql := IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = @t AND column_name = @c) = 0,
    'ALTER TABLE requerimentos ADD COLUMN valor DECIMAL(10,2) NULL', 'SELECT 1');
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := 'pagamento_estado';
SET @sql := IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = @t AND column_name = @c) = 0,
    'ALTER TABLE requerimentos ADD COLUMN pagamento_estado VARCHAR(30) NULL', 'SELECT 1');
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := 'pagamento_metodo';
SET @sql := IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = @t AND column_name = @c) = 0,
    'ALTER TABLE requerimentos ADD COLUMN pagamento_metodo VARCHAR(12) NULL', 'SELECT 1');
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := 'faturacao_pedido_id';
SET @sql := IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = @t AND column_name = @c) = 0,
    'ALTER TABLE requerimentos ADD COLUMN faturacao_pedido_id INT NULL, ADD INDEX ix_req_faturacao_pedido (faturacao_pedido_id)', 'SELECT 1');
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := 'pagamento_dados';
SET @sql := IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = @t AND column_name = @c) = 0,
    'ALTER TABLE requerimentos ADD COLUMN pagamento_dados TEXT NULL', 'SELECT 1');
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := 'pagamento_atualizado_em';
SET @sql := IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = @t AND column_name = @c) = 0,
    'ALTER TABLE requerimentos ADD COLUMN pagamento_atualizado_em DATETIME NULL', 'SELECT 1');
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := 'token_acesso';
SET @sql := IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = @t AND column_name = @c) = 0,
    'ALTER TABLE requerimentos ADD COLUMN token_acesso CHAR(40) NULL', 'SELECT 1');
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;

-- Pedido cancelado (não pago no prazo, ou recusado antes de pagar)
ALTER TABLE requerimentos MODIFY estado ENUM('pendente','em_analise','deferido','indeferido','concluido','cancelado') NULL DEFAULT 'pendente';
