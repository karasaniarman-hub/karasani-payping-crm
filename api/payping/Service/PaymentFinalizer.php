<?php
declare(strict_types=1);

namespace Karasani\PayPing\Service;

interface PaymentFinalizer
{
    public function finalize(int $companyId, int $transactionId, VerifiedPaymentProof $proof): array;
}
