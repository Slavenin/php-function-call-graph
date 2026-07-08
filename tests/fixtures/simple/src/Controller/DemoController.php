<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\OrderService;

final class DemoController
{
    public function __construct(private readonly OrderService $orders)
    {
    }

    public function __invoke(): void
    {
        $this->orders->checkout();
    }
}
