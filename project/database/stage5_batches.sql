-- ==========================================================
-- Stage 5 upgrade: stock batches (oldest stock used first)
-- Run ONCE in phpMyAdmin: select vada_inventory > SQL tab > paste > Go.
-- Safe to run twice: it skips what already exists.
-- ==========================================================

USE vada_inventory;

-- ----------------------------------------------------------
-- stock_batches: every time stock comes in, a batch is created.
-- Each batch has its own price and optional expiry date.
-- Stock going out is taken from the oldest batch first.
-- Current stock = SUM(qty_remaining) of the material's batches.
-- ----------------------------------------------------------
CREATE TABLE IF NOT EXISTS stock_batches (
  id                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  material_id        INT UNSIGNED NOT NULL,
  source_movement_id BIGINT UNSIGNED NULL,
  purchase_item_id   INT UNSIGNED NULL,
  received_date      DATE NOT NULL,
  expiry_date        DATE NULL,
  qty_received       DECIMAL(12,3) NOT NULL,
  qty_remaining      DECIMAL(12,3) NOT NULL,
  unit_cost          DECIMAL(12,2) NULL,
  created_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_batch_fifo (material_id, qty_remaining, received_date, id),
  KEY idx_batch_expiry (expiry_date),
  CONSTRAINT fk_batch_material FOREIGN KEY (material_id) REFERENCES materials (id),
  CONSTRAINT fk_batch_movement FOREIGN KEY (source_movement_id) REFERENCES stock_movements (id) ON DELETE SET NULL,
  CONSTRAINT fk_batch_pitem FOREIGN KEY (purchase_item_id) REFERENCES purchase_items (id) ON DELETE SET NULL,
  CONSTRAINT chk_batch_remaining CHECK (qty_remaining >= 0)
) ENGINE=InnoDB;

-- ----------------------------------------------------------
-- stock_movement_batches: which batch each outgoing movement was taken from
-- ----------------------------------------------------------
CREATE TABLE IF NOT EXISTS stock_movement_batches (
  movement_id BIGINT UNSIGNED NOT NULL,
  batch_id    INT UNSIGNED NOT NULL,
  quantity    DECIMAL(12,3) NOT NULL,
  unit_cost   DECIMAL(12,2) NULL,
  PRIMARY KEY (movement_id, batch_id),
  CONSTRAINT fk_smb_movement FOREIGN KEY (movement_id) REFERENCES stock_movements (id),
  CONSTRAINT fk_smb_batch FOREIGN KEY (batch_id) REFERENCES stock_batches (id)
) ENGINE=InnoDB;

-- Existing stock becomes one starting batch per material,
-- so the batch totals match the current stock.
INSERT INTO stock_batches (material_id, received_date, qty_received, qty_remaining, unit_cost)
SELECT m.id,
       COALESCE((SELECT DATE(MIN(sm.movement_date)) FROM stock_movements sm WHERE sm.material_id = m.id), CURDATE()),
       m.current_stock, m.current_stock, m.latest_price
FROM materials m
WHERE m.current_stock > 0
  AND NOT EXISTS (SELECT 1 FROM stock_batches b WHERE b.material_id = m.id);
