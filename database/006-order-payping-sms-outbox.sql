-- Convert the post-confirmation PayPing SMS claim into a durable outbox row.
-- Apply after 005-order-payping-sms.sql. Worker remains disabled until separately validated.
ALTER TABLE order_payping_sms
    MODIFY COLUMN status ENUM(
        'queued',
        'processing',
        'payment_pending',
        'sent',
        'skipped',
        'failed',
        'unknown',
        'manual_review'
    ) NOT NULL DEFAULT 'queued',
    ADD COLUMN actor_user_id INT NULL AFTER order_id,
    ADD COLUMN available_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER error,
    ADD COLUMN attempts INT UNSIGNED NOT NULL DEFAULT 0 AFTER available_at,
    ADD COLUMN lease_token CHAR(36) NULL AFTER attempts,
    ADD COLUMN lease_until DATETIME NULL AFTER lease_token,
    ADD COLUMN processed_at DATETIME NULL AFTER lease_until,
    ADD KEY idx_order_payping_sms_queue (status, available_at, id),
    ADD KEY idx_order_payping_sms_lease (status, lease_until);

-- Claims created by the pre-outbox synchronous implementation have no lease metadata.
-- Preserve them for human review; never reinterpret them as fresh queued work.
UPDATE order_payping_sms
SET status='manual_review', error='legacy_processing_claim_requires_manual_review'
WHERE status='processing' AND lease_until IS NULL;
