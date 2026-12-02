-- Gestão Vinícola Brasília · migração v16 · dados para NFS-e, estorno parcial e módulo de Eventos
-- Rode uma única vez no phpMyAdmin (aba SQL), depois da v15. Só acrescenta campos e tabelas; nada é apagado.
SET NAMES utf8mb4;

-- 1) Endereço do tomador da NFS-e: número e complemento em campos próprios (o logradouro continua em "endereco").
ALTER TABLE clientes
  ADD COLUMN numero      VARCHAR(20) NULL AFTER endereco,
  ADD COLUMN complemento VARCHAR(60) NULL AFTER numero;

-- 2) Tours: estorno com valor (total ou parcial), pessoas canceladas e controle da NFS-e.
ALTER TABLE tour_vendas
  ADD COLUMN valor_estornado DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER estorno,
  ADD COLUMN estorno_data    DATE          NULL AFTER valor_estornado,
  ADD COLUMN qtd_cancelada   INT UNSIGNED  NOT NULL DEFAULT 0 AFTER estorno_data,
  ADD COLUMN nfse_status     ENUM('pendente','emitida','nao_emitir') NOT NULL DEFAULT 'pendente',
  ADD COLUMN nfse_numero     VARCHAR(30)   NULL,
  ADD COLUMN nfse_em         DATETIME      NULL,
  ADD COLUMN nfse_por        VARCHAR(120)  NULL;

-- Estornos já marcados como "realizado" eram sempre do valor inteiro: grava o valor estornado.
UPDATE tour_vendas SET valor_estornado = valor_pago, qtd_cancelada = qtd WHERE estorno = 'realizado';

-- 3) Eventos: o cadastro do evento (nome, data, horário, lugares, preço) e as vendas de cada evento.
CREATE TABLE IF NOT EXISTS eventos (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nome        VARCHAR(120)  NOT NULL,
  data_evento DATE          NOT NULL,
  horario     TIME          NOT NULL,
  capacidade  INT UNSIGNED  NULL,             -- lugares (vazio = sem limite)
  preco       DECIMAL(10,2) NULL,             -- preço por pessoa (sugestão no lançamento da venda)
  descricao   VARCHAR(500)  NULL,
  ativo       TINYINT(1)    NOT NULL DEFAULT 1,
  criado_por  INT UNSIGNED  NULL,
  criado_em   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_eventos_data (data_evento)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS evento_vendas (
  id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  evento_id        INT UNSIGNED  NOT NULL,
  cliente_id       INT UNSIGNED  NOT NULL,
  qtd              INT UNSIGNED  NOT NULL DEFAULT 1,
  valor_pago       DECIMAL(10,2) NOT NULL DEFAULT 0,
  modalidade       ENUM('pix','link') NOT NULL DEFAULT 'pix',
  recebido         TINYINT(1)    NOT NULL DEFAULT 0,
  data_recebimento DATE          NULL,
  comprovante      VARCHAR(80)   NULL,
  comentario       VARCHAR(255)  NULL,
  presenca         ENUM('pendente','presente','ausente') NOT NULL DEFAULT 'pendente',
  presenca_em      DATETIME      NULL,
  presenca_por     INT UNSIGNED  NULL,
  estorno          ENUM('nenhum','solicitado','realizado','negado') NOT NULL DEFAULT 'nenhum',
  valor_estornado  DECIMAL(10,2) NOT NULL DEFAULT 0,
  estorno_data     DATE          NULL,
  qtd_cancelada    INT UNSIGNED  NOT NULL DEFAULT 0,
  nfse_status      ENUM('pendente','emitida','nao_emitir') NOT NULL DEFAULT 'pendente',
  nfse_numero      VARCHAR(30)   NULL,
  nfse_em          DATETIME      NULL,
  nfse_por         VARCHAR(120)  NULL,
  email_enviado_em DATETIME      NULL,
  criado_por       INT UNSIGNED  NULL,
  criado_em        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_evv_evento (evento_id),
  INDEX idx_evv_cliente (cliente_id),
  CONSTRAINT fk_evv_evento  FOREIGN KEY (evento_id)  REFERENCES eventos(id)  ON DELETE RESTRICT,
  CONSTRAINT fk_evv_cliente FOREIGN KEY (cliente_id) REFERENCES clientes(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
