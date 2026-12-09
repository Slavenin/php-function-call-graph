<?php

declare(strict_types=1);

namespace App;

interface Services
{
    public function forCustomer(int $customerId): void;
}

final class ConcreteServices implements Services
{
    public function forCustomer(int $customerId): void
    {
    }
}

final class Consumer
{
    private $services;

    public function __construct(Services $services)
    {
        $this->services = $services;
    }

    public function request(int $customerId): void
    {
        $this->services->forCustomer($customerId);
    }
}
