-- Dono do estoque (NETO ou HEBERT, o credor) e pneu sem nota fiscal (S/N)
ALTER TABLE products ADD COLUMN owner VARCHAR(30) NOT NULL DEFAULT 'NETO' AFTER condition_type, ADD COLUMN no_invoice TINYINT(1) NOT NULL DEFAULT 0 AFTER owner, ADD INDEX idx_products_owner (owner)
