<?php
namespace App;

// Note: the interface does NOT declare charge() — mirroring the real case where
// RepaymentInterface never declares chargeFromCard(). The method lives only on
// the concrete leaf classes.
interface PaymentInterface
{
    public function name(): string;
}
