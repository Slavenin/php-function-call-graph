<?php
namespace App;

// The one class that DIRECTLY implements PaymentInterface — but it does not
// declare charge(). A single-level implementor search stops here and finds
// nothing, which is the bug.
abstract class AbstractPayment implements PaymentInterface
{
    public function name(): string
    {
        return 'payment';
    }
}
