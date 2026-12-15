-- One journal/nonce/hash with multiple immutable recipient items.
ALTER TABLE central_wallet_payouts
    ADD COLUMN IF NOT EXISTS payout_kind VARCHAR(16) NOT NULL DEFAULT 'single',
    ADD COLUMN IF NOT EXISTS batch_reference VARCHAR(66) NULL,
    ADD COLUMN IF NOT EXISTS manifest_sha256 VARCHAR(64) NULL,
    ADD COLUMN IF NOT EXISTS batch_code_sha256 VARCHAR(64) NULL;

CREATE TABLE IF NOT EXISTS central_wallet_payout_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    intent_id BIGINT UNSIGNED NOT NULL,
    account_id INT UNSIGNED NOT NULL,
    coin_id INT UNSIGNED NOT NULL,
    recipient VARCHAR(42) NOT NULL,
    amount DECIMAL(28,8) NOT NULL,
    amount_atoms VARCHAR(78) NOT NULL,
    payout_id INT UNSIGNED NULL,
    UNIQUE KEY central_batch_account(intent_id,account_id),
    UNIQUE KEY central_batch_recipient(intent_id,recipient),
    KEY central_batch_account_history(account_id,intent_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS central_wallet_account_reservations (
    account_id INT UNSIGNED NOT NULL PRIMARY KEY,
    intent_id BIGINT UNSIGNED NOT NULL,
    KEY central_reservation_intent(intent_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE central_wallet_automation
    ADD COLUMN IF NOT EXISTS batch_enabled TINYINT NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS batch_size INT UNSIGNED NOT NULL DEFAULT 20,
    ADD COLUMN IF NOT EXISTS batch_contract VARCHAR(42) NULL;
