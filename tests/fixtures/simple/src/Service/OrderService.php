<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\OrderRepository;

final class OrderService
{
    private AuditService $audit;

    public function __construct(
        private readonly OrderRepository $repository,
        AuditService $audit,
    ) {
        $this->audit = $audit;
    }

    public function checkout(): void
    {
        $this->repository->save();
        $this->audit->record();
    }
}
