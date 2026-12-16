<?php
declare(strict_types=1);

namespace Karasani\PayPing\Service;

use RuntimeException;

final class PayPingReviewRequired extends RuntimeException
{
    public function __construct(public readonly string $reasonCode)
    {
        parent::__construct('Payment requires manual review: ' . $reasonCode);
    }
}
