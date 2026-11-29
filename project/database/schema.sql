-- ==========================================================
-- Vada Shop Inventory System - Stage 1 schema
-- Import this file using phpMyAdmin (Import tab) or the mysql CLI.
-- It creates the database and all tables. It inserts NO fake data.
-- ==========================================================

CREATE DATABASE IF NOT EXISTS vada_inventory
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE vada_inventory;

-- ----------------------------------------------------------
-- users: the shop owner's login (created in Stage 2, no default password)
-- ----------------------------------------------------------
CREATE TABLE IF NOT EXISTS users (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  username      VARCHAR(50)  NOT NULL,
  password_hash VARCHAR(255) NOT NULL,          -- result of password_hash()
  full_name     VARCHAR(100) NOT NULL,
  is_active     TINYINT(1)   NOT NULL DEFAULT 1,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_username (username)
) ENGINE=InnoDB;

-- ----------------------------------------------------------
-- suppliers
-- ----------------------------------------------------------
CREATE TABLE IF NOT EXISTS suppliers (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name       VARCHAR(120) NOT NULL,
  phone      VARCHAR(20)  NOT NULL,
  address    VARCHAR(255) NULL,
  notes      TEXT         NULL,
  is_active  TINYINT(1)   NOT NULL DEFAULT 1,
  created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_suppliers_name (name)
) ENGINE=InnoDB;

-- ----------------------------------------------------------
-- materials: raw materials. Each has ONE base unit.
-- current_stock is a cached total. The real record is stock_movements.
-- ----------------------------------------------------------
CREATE TABLE IF NOT EXISTS materials (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name              VARCHAR(100) NOT NULL,
  category          VARCHAR(60)  NOT NULL DEFAULT 'General',
  unit              ENUM('kg','gram','litre','ml','packet','piece') NOT NULL,
  current_stock     DECIMAL(12,3) NOT NULL DEFAULT 0.000,
  min_stock         DECIMAL(12,3) NOT NULL DEFAULT 0.000,
  latest_price      DECIMAL(12,2) NULL,          -- price per unit of the latest purchase
  shelf_life_days   SMALLINT UNSIGNED NULL,      -- typical days before it spoils (optional)
  default_supplier_id INT UNSIGNED NULL,
  is_active         TINYINT(1)   NOT NULL DEFAULT 1,
  created_at        TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_materials_name (name),
  KEY idx_materials_active (is_active),
  CONSTRAINT fk_materials_supplier FOREIGN KEY (default_supplier_id)
    REFERENCES suppliers (id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- ----------------------------------------------------------
-- supplier_materials: which materials each supplier provides
-- ----------------------------------------------------------
CREATE TABLE IF NOT EXISTS supplier_materials (
  supplier_id INT UNSIGNED NOT NULL,
  material_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (supplier_id, material_id),
  CONSTRAINT fk_sm_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers (id) ON DELETE CASCADE,
  CONSTRAINT fk_sm_material FOREIGN KEY (material_id) REFERENCES materials (id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ----------------------------------------------------------
-- purchases (one bill) and purchase_items (lines on the bill)
-- ----------------------------------------------------------
CREATE TABLE IF NOT EXISTS purchases (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  supplier_id   INT UNSIGNED NULL,
  purchase_date DATE         NOT NULL,
  total_cost    DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  notes         VARCHAR(255) NULL,
  created_by    INT UNSIGNED NOT NULL,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_purchases_date (purchase_date),
  CONSTRAINT fk_purchases_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers (id) ON DELETE SET NULL,
  CONSTRAINT fk_purchases_user FOREIGN KEY (created_by) REFERENCES users (id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS purchase_items (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  purchase_id INT UNSIGNED NOT NULL,
  material_id INT UNSIGNED NOT NULL,
  quantity    DECIMAL(12,3) NOT NULL,
  unit_price  DECIMAL(12,2) NOT NULL,            -- historical price, never rewritten
  line_total  DECIMAL(12,2) NOT NULL,            -- quantity x unit_price
  PRIMARY KEY (id),
  KEY idx_pi_material (material_id),
  CONSTRAINT fk_pi_purchase FOREIGN KEY (purchase_id) REFERENCES purchases (id) ON DELETE CASCADE,
  CONSTRAINT fk_pi_material FOREIGN KEY (material_id) REFERENCES materials (id),
  CONSTRAINT chk_pi_qty CHECK (quantity > 0),
  CONSTRAINT chk_pi_price CHECK (unit_price >= 0)
) ENGINE=InnoDB;

-- ----------------------------------------------------------
-- stock_movements: the ledger. Every stock change is a row here.
-- quantity_change is SIGNED: positive adds stock, negative removes it.
--   opening     + initial stock when a material is first set up
--   purchase    + linked to purchases
--   addition    + manual increase (reason required)
--   consumption - raw material used
--   wastage     - spoiled or thrown away
--   reduction   - manual decrease (reason required)
--   production  - estimated use from a recipe batch
-- Current stock = SUM(quantity_change) for that material.
-- ----------------------------------------------------------
CREATE TABLE IF NOT EXISTS stock_movements (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  material_id     INT UNSIGNED NOT NULL,
  movement_type   ENUM('opening','purchase','addition','consumption','wastage','reduction','production') NOT NULL,
  quantity_change DECIMAL(12,3) NOT NULL,
  unit_cost       DECIMAL(12,2) NULL,            -- price per unit when known (purchases, opening)
  reason          VARCHAR(255) NULL,
  reference_type  VARCHAR(30)  NULL,             -- e.g. 'purchase', 'production_batch'
  reference_id    INT UNSIGNED NULL,
  movement_date   DATETIME     NOT NULL,
  created_by      INT UNSIGNED NOT NULL,
  created_at      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_sm_material_date (material_id, movement_date),
  KEY idx_sm_type_date (movement_type, movement_date),
  CONSTRAINT fk_sm_material2 FOREIGN KEY (material_id) REFERENCES materials (id),
  CONSTRAINT fk_sm_user FOREIGN KEY (created_by) REFERENCES users (id),
  CONSTRAINT chk_sm_nonzero CHECK (quantity_change <> 0)
) ENGINE=InnoDB;

-- ----------------------------------------------------------
-- products, recipes, recipe_items, production_batches
-- ----------------------------------------------------------
CREATE TABLE IF NOT EXISTS products (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name       VARCHAR(100) NOT NULL,
  is_active  TINYINT(1)   NOT NULL DEFAULT 1,
  created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_products_name (name)
) ENGINE=InnoDB;

-- One recipe per product. yield_units = how many pieces one recipe batch makes.
CREATE TABLE IF NOT EXISTS recipes (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  product_id  INT UNSIGNED NOT NULL,
  yield_units INT UNSIGNED NOT NULL DEFAULT 1,
  notes       VARCHAR(255) NULL,
  updated_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_recipes_product (product_id),
  CONSTRAINT fk_recipes_product FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE,
  CONSTRAINT chk_recipes_yield CHECK (yield_units > 0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS recipe_items (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  recipe_id   INT UNSIGNED NOT NULL,
  material_id INT UNSIGNED NOT NULL,
  quantity    DECIMAL(12,3) NOT NULL,            -- in the material's own unit, per recipe batch
  PRIMARY KEY (id),
  UNIQUE KEY uq_recipe_material (recipe_id, material_id),
  CONSTRAINT fk_ri_recipe FOREIGN KEY (recipe_id) REFERENCES recipes (id) ON DELETE CASCADE,
  CONSTRAINT fk_ri_material FOREIGN KEY (material_id) REFERENCES materials (id),
  CONSTRAINT chk_ri_qty CHECK (quantity > 0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS production_batches (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  product_id       INT UNSIGNED NOT NULL,
  batch_date       DATETIME     NOT NULL,
  recipe_batches   DECIMAL(8,2) NOT NULL DEFAULT 1.00,  -- how many times the recipe was made
  units_produced   INT UNSIGNED NULL,                   -- actual pieces made, if counted
  units_unsold     INT UNSIGNED NULL,                   -- leftover or thrown away, if counted
  notes            VARCHAR(255) NULL,
  created_by       INT UNSIGNED NOT NULL,
  created_at       TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_pb_date (batch_date),
  CONSTRAINT fk_pb_product FOREIGN KEY (product_id) REFERENCES products (id),
  CONSTRAINT fk_pb_user FOREIGN KEY (created_by) REFERENCES users (id)
) ENGINE=InnoDB;

-- ----------------------------------------------------------
-- settings (shop name etc.) and audit_log (who did what)
-- ----------------------------------------------------------
CREATE TABLE IF NOT EXISTS settings (
  setting_key   VARCHAR(60)  NOT NULL,
  setting_value VARCHAR(255) NULL,
  PRIMARY KEY (setting_key)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS audit_log (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id    INT UNSIGNED NULL,
  action     VARCHAR(60)  NOT NULL,              -- e.g. 'login', 'material_edit'
  details    VARCHAR(500) NULL,
  ip_address VARCHAR(45)  NULL,
  created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_audit_created (created_at)
) ENGINE=InnoDB;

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
