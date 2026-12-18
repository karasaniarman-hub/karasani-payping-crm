<?php
declare(strict_types=1);

// Explicit dependency order for the Development Starter. The host CRM may
// replace this with its approved autoloader after integration review.
$files = [
    __DIR__ . '/Security/WrappedDataKey.php',
    __DIR__ . '/Security/KmsKeyEncryptionService.php',
    __DIR__ . '/Security/TenantSecretCipher.php',
    __DIR__ . '/Security/VaultTokenProvider.php',
    __DIR__ . '/Security/VaultTokenFileProvider.php',
    __DIR__ . '/Security/VaultTransitClient.php',
    __DIR__ . '/Security/VaultTransitKmsKeyEncryptionService.php',
    __DIR__ . '/Security/KmsRuntime.php',
    __DIR__ . '/PayPingTransport.php',
    __DIR__ . '/PayPingClient.php',
    __DIR__ . '/PayPingCallbackParser.php',
    __DIR__ . '/CallbackToken.php',
    __DIR__ . '/PaymentCapacity.php',
    __DIR__ . '/PaymentStateMachine.php',
    __DIR__ . '/VerifyResponseValidator.php',
    __DIR__ . '/Accounting/PaymentJournalPolicy.php',
    __DIR__ . '/Accounting/PayPingJournalWriter.php',
    __DIR__ . '/Service/PaymentInitiationException.php',
    __DIR__ . '/Service/PaymentInitiationRepository.php',
    __DIR__ . '/Service/TenantPayPingSecretProvider.php',
    __DIR__ . '/Service/PayPingPaymentInitiator.php',
    __DIR__ . '/Service/OrderPayPingSmsOutboxWorker.php',
    __DIR__ . '/Service/PaymentCallbackRepository.php',
    __DIR__ . '/Service/PayPingCallbackReceiver.php',
    __DIR__ . '/Service/VerifiedPaymentProof.php',
    __DIR__ . '/Service/PayPingVerifyProofFactory.php',
    __DIR__ . '/Service/PaymentFinalizer.php',
    __DIR__ . '/Service/PaymentFinalizationRepository.php',
    __DIR__ . '/Service/PayPingReviewRequired.php',
    __DIR__ . '/Service/PayPingPaymentFinalizer.php',
    __DIR__ . '/Service/VerifyWorkerRepository.php',
    __DIR__ . '/Service/PayPingVerifyWorker.php',
    __DIR__ . '/Persistence/PdoPaymentInitiationRepository.php',
    __DIR__ . '/Persistence/PdoPaymentCallbackRepository.php',
    __DIR__ . '/Persistence/PdoPaymentFinalizationRepository.php',
    __DIR__ . '/Persistence/PdoVerifyWorkerRepository.php',
    __DIR__ . '/Persistence/PdoTenantPayPingSecretRepository.php',
    __DIR__ . '/Service/PdoTenantPayPingSecretProvider.php',
    __DIR__ . '/Service/TenantPayPingCredentialManager.php',
];
foreach ($files as $file) {
    if (!is_file($file)) {
        throw new RuntimeException('PayPing bootstrap dependency missing: ' . basename($file));
    }
    require_once $file;
}
unset($files, $file);
