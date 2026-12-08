<?php

namespace App\Contracts;

/**
 * Optional capability for an SMS adapter that receives a provider message
 * reference from a successful send. Kept separate from SmsOtpDelivery so the
 * existing contract (and its test doubles) stay unchanged.
 */
interface ReportsProviderReference
{
    public function providerReference(): ?string;
}
