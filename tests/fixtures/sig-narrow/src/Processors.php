<?php
namespace App;

final class CardProcessor
{
    // Passes a CardApi, so this call can only land on CardPayment::charge.
    public function run(PaymentInterface $payment, CardApi $api): void
    {
        $payment->charge($api);
    }
}

final class WalletProcessor
{
    // Passes a WalletApi, so this call can only land on WalletPayment::charge.
    public function run(PaymentInterface $payment, WalletApi $api): void
    {
        $payment->charge($api);
    }
}
