<?php
namespace App;

interface PaymentInterface
{
    public function name(): string;
}

abstract class AbstractPayment implements PaymentInterface
{
    public function name(): string
    {
        return 'payment';
    }
}

final class CardApi
{
}

final class WalletApi
{
}

// Two implementors reached only transitively (via AbstractPayment), both
// declaring charge() with the SAME arity but a DIFFERENT argument type — the
// only thing that tells the two call sites apart.
final class CardPayment extends AbstractPayment
{
    public function charge(CardApi $api): void
    {
    }
}

final class WalletPayment extends AbstractPayment
{
    public function charge(WalletApi $api): void
    {
    }
}
