-- SOMENTE PARA TESTES AUTOMÁTICOS (GitHub Actions). Não rodar no servidor.
-- Reconstrução do esquema anterior à migração v6 (tabelas das versões 1 a 5), a partir do código.
SET NAMES utf8mb4;
CREATE TABLE usuarios (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, nome VARCHAR(120) NOT NULL, email VARCHAR(160) NOT NULL UNIQUE,
  senha_hash VARCHAR(255) NOT NULL, perfil ENUM('admin','cadastrador','consulta_tour','consulta_cd','cadastrador_cd','motorista_cd') NULL,
  status ENUM('ativo','pendente','bloqueado') NOT NULL DEFAULT 'pendente', criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE clientes (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, nome VARCHAR(160) NOT NULL, cpf VARCHAR(14) NULL, telefone VARCHAR(30) NULL, email VARCHAR(160) NULL,
  data_nascimento DATE NULL, cidade VARCHAR(100) NULL, uf CHAR(2) NULL, clube_beneficios TINYINT(1) NOT NULL DEFAULT 0, observacoes TEXT NULL,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE guias (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, nome VARCHAR(120) NOT NULL, funcao ENUM('guia','sommelier','ambos') NOT NULL DEFAULT 'guia',
  telefone VARCHAR(30) NULL, email VARCHAR(160) NULL, ativo TINYINT(1) NOT NULL DEFAULT 1, criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE tour_vendas (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, cliente_id INT UNSIGNED NOT NULL, guia_id INT UNSIGNED NULL, data_tour DATE NOT NULL, horario TIME NOT NULL,
  qtd INT UNSIGNED NOT NULL DEFAULT 1, valor_pago DECIMAL(10,2) NOT NULL DEFAULT 0, modalidade ENUM('pix','link') NOT NULL DEFAULT 'pix',
  recebido TINYINT(1) NOT NULL DEFAULT 0, data_recebimento DATE NULL, comprovante VARCHAR(80) NULL, comentario VARCHAR(255) NULL,
  presenca ENUM('pendente','presente','ausente') NOT NULL DEFAULT 'pendente', presenca_em DATETIME NULL, presenca_por INT UNSIGNED NULL,
  estorno ENUM('nenhum','solicitado','realizado','negado') NOT NULL DEFAULT 'nenhum', email_enviado_em DATETIME NULL,
  criado_por INT UNSIGNED NULL, criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_tv_cliente FOREIGN KEY (cliente_id) REFERENCES clientes(id), CONSTRAINT fk_tv_guia FOREIGN KEY (guia_id) REFERENCES guias(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE auditoria (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, usuario_id INT UNSIGNED NULL, usuario_nome VARCHAR(120) NOT NULL, entidade VARCHAR(30) NOT NULL,
  entidade_id INT UNSIGNED NOT NULL DEFAULT 0, operacao VARCHAR(120) NOT NULL, detalhes TEXT NULL, criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_aud_ent (entidade, entidade_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE cd_vinicolas (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, nome VARCHAR(120) NOT NULL, responsavel VARCHAR(120) NULL, email VARCHAR(160) NULL, ativo TINYINT(1) NOT NULL DEFAULT 1,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE cd_motoristas (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, nome VARCHAR(120) NOT NULL, telefone VARCHAR(30) NULL, usuario_id INT UNSIGNED NULL, ativo TINYINT(1) NOT NULL DEFAULT 1,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE cd_entregas (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, vinicola_id INT UNSIGNED NOT NULL, motorista_id INT UNSIGNED NULL, data_entrega DATE NOT NULL, descricao VARCHAR(255) NULL,
  valor DECIMAL(10,2) NOT NULL DEFAULT 0, cliente_nome VARCHAR(160) NULL, cliente_email VARCHAR(160) NULL, cliente_telefone VARCHAR(30) NULL, endereco VARCHAR(255) NULL,
  status ENUM('agendada','entregue','cancelada') NOT NULL DEFAULT 'agendada', entregue_em DATETIME NULL, entregue_por INT UNSIGNED NULL, obs_motorista VARCHAR(500) NULL,
  nfe_numero VARCHAR(20) NULL, criado_por INT UNSIGNED NULL, criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE cd_extratos (
  vinicola_id INT UNSIGNED NOT NULL, mes CHAR(7) NOT NULL, qtd INT UNSIGNED NOT NULL DEFAULT 0, total DECIMAL(10,2) NOT NULL DEFAULT 0, enviado_em DATETIME NULL,
  PRIMARY KEY (vinicola_id, mes)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
