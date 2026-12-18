-- PayPing tenant credential vault — envelope encryption only.
-- KEK remains in an external KMS/HSM. This migration stores ciphertext and wrapped DEKs only.
CREATE TABLE IF NOT EXISTS tenant_payping_secret_vault (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    secret_ref CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    company_id INT NOT NULL,
    provider VARCHAR(24) NOT NULL DEFAULT 'payping',
    secret_version VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    kms_key_id VARCHAR(191) NOT NULL,
    wrapped_dek VARBINARY(2048) NOT NULL,
    ciphertext VARBINARY(8192) NOT NULL,
    nonce BINARY(12) NOT NULL,
    auth_tag BINARY(16) NOT NULL,
    credential_fingerprint CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    status ENUM('active','retired','revoked') NOT NULL DEFAULT 'active',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    retired_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_tppsv_secret_ref (secret_ref),
    UNIQUE KEY uq_tppsv_company_provider_version (company_id, provider, secret_version),
    KEY idx_tppsv_company_status (company_id, provider, status),
    CONSTRAINT fk_tppsv_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE RESTRICT,
    CONSTRAINT chk_tppsv_wrapped_dek CHECK (OCTET_LENGTH(wrapped_dek) > 0),
    CONSTRAINT chk_tppsv_ciphertext CHECK (OCTET_LENGTH(ciphertext) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Existing tenant_payment_provider_settings.secret_ref now points to the vault secret_ref.
-- No plaintext credential is stored in this settings table.
