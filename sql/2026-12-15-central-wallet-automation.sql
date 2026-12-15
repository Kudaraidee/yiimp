-- Install disabled. Only an administrator can opt into preparation or sending.
ALTER TABLE central_wallet_payouts
    ADD COLUMN IF NOT EXISTS origin VARCHAR(16) NOT NULL DEFAULT 'manual';

CREATE TABLE IF NOT EXISTS central_wallet_automation (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    mode VARCHAR(16) NOT NULL DEFAULT 'off',
    minimum_amount DECIMAL(28,8) NULL,
    interval_seconds INT UNSIGNED NULL,
    revision INT UNSIGNED NOT NULL DEFAULT 0,
    updated_by INT UNSIGNED NULL,
    updated_at INT UNSIGNED NULL,
    last_checked_at INT UNSIGNED NULL,
    last_state VARCHAR(32) NULL,
    last_message VARCHAR(255) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO central_wallet_automation (id,mode) VALUES (1,'off');
