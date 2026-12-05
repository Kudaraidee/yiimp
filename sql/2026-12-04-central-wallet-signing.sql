-- Apply after 2026-12-04-central-wallet-payouts.sql.
-- Persist the signed bytes and their hash BEFORE broadcasting, so retries reuse them.
ALTER TABLE central_wallet_payouts
    ADD COLUMN IF NOT EXISTS signing_mode VARCHAR(16) NOT NULL DEFAULT 'browser',
    ADD COLUMN IF NOT EXISTS raw_transaction TEXT NULL,
    ADD COLUMN IF NOT EXISTS broadcast_at INT UNSIGNED NULL;
