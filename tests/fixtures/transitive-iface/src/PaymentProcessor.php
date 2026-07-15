<?php
namespace App;

final class PaymentProcessor
{
    // Dispatches charge() through the interface type, exactly like
    // PaymaticoLinkedCardProvider::chargeByRepayment calling
    // $repayment->chargeFromCard() on a RepaymentInterface.
    public function process(PaymentInterface $payment): void
    {
        $payment->charge(100);
    }
}
