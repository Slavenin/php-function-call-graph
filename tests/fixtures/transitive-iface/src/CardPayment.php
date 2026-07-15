<?php
namespace App;

// Implements PaymentInterface only transitively (via AbstractPayment) and is the
// only class that declares charge(). The incoming edge to this method is what
// used to be missing.
final class CardPayment extends AbstractPayment
{
    public function charge(int $amount): void
    {
        // target method
    }
}
