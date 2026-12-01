-- Tabela de usuários
CREATE TABLE IF NOT EXISTS usuarios (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nome VARCHAR(100) NOT NULL,
    email VARCHAR(100) NOT NULL UNIQUE,
    senha VARCHAR(255) NOT NULL,
    nivel ENUM('admin', 'usuario') NOT NULL DEFAULT 'usuario',
    token_reset VARCHAR(255) DEFAULT NULL,
    token_expiracao DATETIME DEFAULT NULL,
    criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    atualizado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS manufacturers (
    id VARCHAR(36) NOT NULL,
    name VARCHAR(255) NOT NULL,
    logo_url TEXT,
    lead_time_days INT NULL DEFAULT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Create products table
CREATE TABLE IF NOT EXISTS products (
    id VARCHAR(36) NOT NULL,
    name VARCHAR(255) NOT NULL,
    manufacturer_id VARCHAR(36) NOT NULL,
    stock INT NOT NULL,
    min_stock INT NOT NULL,
    image_url TEXT,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    FOREIGN KEY (manufacturer_id) REFERENCES manufacturers(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Create inventory_movements table
CREATE TABLE IF NOT EXISTS inventory_movements (
    id VARCHAR(36) NOT NULL,
    product_id VARCHAR(36) NOT NULL,
    type ENUM('entrada', 'saida') NOT NULL,
    movement_reason ENUM('venda', 'perda', 'ajuste', 'transferencia', 'compra', 'outro') NULL DEFAULT NULL,
    quantity INT NOT NULL,
    notes TEXT,
    created_at DATETIME NOT NULL,
    created_by VARCHAR(36) NOT NULL,
    PRIMARY KEY (id),
    FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tabela de Notificações
CREATE TABLE IF NOT EXISTS notifications (
    id INT AUTO_INCREMENT PRIMARY KEY,
    type ENUM('warning', 'success', 'info', 'danger') NOT NULL DEFAULT 'info',
    category VARCHAR(40) NOT NULL DEFAULT 'geral',
    notification_key VARCHAR(120) NULL,
    message TEXT NOT NULL,
    link VARCHAR(255) NULL,
    payload TEXT NULL,
    is_read BOOLEAN DEFAULT FALSE,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL,
    INDEX idx_notifications_key (notification_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tabela de Configurações de Reposição
CREATE TABLE IF NOT EXISTS replenishment_settings (
    setting_key VARCHAR(64) NOT NULL,
    setting_value VARCHAR(255) NOT NULL,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO replenishment_settings (setting_key, setting_value) VALUES
    ('default_lead_time_days', '7'),
    ('safety_margin_days', '5'),
    ('planning_horizon_days', '30'),
    ('min_sales_events', '2');

-- Tabela de Vínculos de Códigos de Produtos
CREATE TABLE IF NOT EXISTS product_code_mappings (
    id VARCHAR(36) NOT NULL,
    store_code VARCHAR(80) NOT NULL DEFAULT '',
    external_code VARCHAR(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    product_id VARCHAR(36) NULL,
    reference_name VARCHAR(255) NULL,
    expected_name VARCHAR(255) NULL,
    notes TEXT NULL,
    needs_confirmation TINYINT(1) NOT NULL DEFAULT 0,
    confirmed_by INT NULL,
    confirmed_at DATETIME NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    INDEX idx_pcm_lookup (store_code, external_code, is_active),
    INDEX idx_pcm_product (product_id),
    INDEX idx_pcm_confirmation (needs_confirmation, is_active),
    CONSTRAINT fk_pcm_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tabela de Histórico de Importações de Vendas
CREATE TABLE IF NOT EXISTS sales_imports (
    id VARCHAR(36) NOT NULL,
    filename VARCHAR(255) NOT NULL,
    file_hash CHAR(64) NOT NULL,
    store_code VARCHAR(80) NOT NULL DEFAULT '',
    has_sale_identifiers TINYINT(1) NOT NULL DEFAULT 0,
    duplicate_warning_acknowledged TINYINT(1) NOT NULL DEFAULT 0,
    status ENUM('preview', 'completed', 'partial', 'cancelled', 'failed') NOT NULL DEFAULT 'preview',
    total_rows INT NOT NULL DEFAULT 0,
    total_quantity DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    recognized_products_count INT NOT NULL DEFAULT 0,
    pending_rows_count INT NOT NULL DEFAULT 0,
    processed_quantity INT NOT NULL DEFAULT 0,
    failed_count INT NOT NULL DEFAULT 0,
    summary_json LONGTEXT NULL,
    created_by VARCHAR(36) NOT NULL,
    created_at DATETIME NOT NULL,
    confirmed_at DATETIME NULL,
    PRIMARY KEY (id),
    INDEX idx_si_hash (file_hash, status),
    INDEX idx_si_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tabela de Itens/Linhas das Importações de Vendas
CREATE TABLE IF NOT EXISTS sales_import_items (
    id VARCHAR(36) NOT NULL,
    import_id VARCHAR(36) NOT NULL,
    row_number INT NOT NULL,
    store_code VARCHAR(80) NOT NULL DEFAULT '',
    sale_identifier VARCHAR(120) NULL,
    row_fingerprint CHAR(64) NOT NULL,
    external_code VARCHAR(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    quantity_raw VARCHAR(64) NOT NULL,
    quantity DECIMAL(12,2) NULL,
    product_id VARCHAR(36) NULL,
    mapping_id VARCHAR(36) NULL,
    movement_id VARCHAR(36) NULL,
    status ENUM(
        'matched',
        'pending_confirmation',
        'unknown_code',
        'ambiguous_code',
        'name_mismatch',
        'invalid_quantity',
        'insufficient_stock',
        'duplicate_sale',
        'processed',
        'skipped',
        'failed'
    ) NOT NULL,
    status_message TEXT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    INDEX idx_sii_import (import_id),
    INDEX idx_sii_sale_id (store_code, sale_identifier),
    INDEX idx_sii_product (product_id),
    INDEX idx_sii_movement (movement_id),
    CONSTRAINT fk_sii_import FOREIGN KEY (import_id) REFERENCES sales_imports(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Create indexes for better query performance
-- (Check if index exists logic is not standard SQL, dropping if exists or just ignoring errors is easier. 
-- For simplicity, we assume if tables are new, indexes are needed. if tables exist, indexes might exist.
-- MySQL CREATE INDEX IF NOT EXISTS is only available in recent versions.
-- We will suppress errors for indexes in the execution script or leave them as is, 
-- but since the user error is TABLE NOT FOUND, we assume fresh start for these tables.)

-- Inserir usuário admin padrão, senha: 
INSERT IGNORE INTO usuarios (nome, email, senha, nivel) VALUES 
('Cris', 'cris@suplementostore.com.br', '$2y$10$xcXi.KKqMtiqq/gI7hI3fOUqsHAb5rvpLXpYX06Z6zhWosTlPRtP2', 'admin'); 

-- Inicializar notificação de boas vindas
INSERT INTO notifications (type, message, created_at) 
SELECT 'info', 'Bem-vindo ao novo sistema de Notificações!', NOW()
WHERE NOT EXISTS (SELECT 1 FROM notifications LIMIT 1);
 