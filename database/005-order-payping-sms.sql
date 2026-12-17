-- One non-retryable post-confirmation PayPing SMS claim per tenant order.
-- A claim is created before PayPing Create or Homa send; ambiguous outcomes require manual review.
CREATE TABLE IF NOT EXISTS order_payping_sms (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    company_id INT NOT NULL,
    order_id BIGINT UNSIGNED NOT NULL,
    status ENUM(
        'processing',
        'payment_pending',
        'sent',
        'skipped',
        'failed',
        'unknown',
        'manual_review'
    ) NOT NULL DEFAULT 'processing',
    phone VARCHAR(24) NULL,
    payment_transaction_id BIGINT UNSIGNED NULL,
    provider_message_id VARCHAR(128) NULL,
    error VARCHAR(1000) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_order_payping_sms_tenant_order (company_id, order_id),
    KEY idx_order_payping_sms_status_updated (status, updated_at),
    KEY idx_order_payping_sms_order (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
