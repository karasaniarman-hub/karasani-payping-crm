<?php
declare(strict_types=1);

namespace Karasani\PayPing\Service;

use DomainException;

final class PaymentInitiationException extends DomainException
{
    public function __construct(public readonly string $reasonCode)
    {
        parent::__construct($reasonCode);
    }
}
