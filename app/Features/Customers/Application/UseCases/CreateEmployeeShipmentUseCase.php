<?php

namespace App\Features\Customers\Application\UseCases;

use App\Features\Customers\Application\DTOs\CreateShipmentDTO;
use App\Features\Customers\Infrastructure\Persistence\Models\Customer;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Employees\Domain\Repositories\EmployeeRepositoryInterface;
use App\Features\Users\Infrastructure\Persistence\Models\User;

/**
 * In-branch shipment creation: a branch employee serves a walk-in
 * customer at the counter and creates the shipment on their behalf
 * (the designs' 7-step in-branch wizard). The customer must already
 * exist; the creation itself is delegated to the shared
 * CreateCustomerShipmentUseCase path, so the price, the pickup
 * verification code and the customer notification are identical to
 * what the customer's own app flow would produce. The serving
 * employee is recorded on the shipment (created_by_employee_id).
 */
class CreateEmployeeShipmentUseCase
{
    public function __construct(
        private readonly EmployeeRepositoryInterface $employees,
        private readonly CreateCustomerShipmentUseCase $createShipment,
    ) {}

    public function execute(User $actor, int $customerId, CreateShipmentDTO $dto): Shipment
    {
        $employee = $this->employees->findByUserId($actor->id);

        if ($employee === null) {
            abort(403, __('errors.unauthorized'));
        }

        $customer = Customer::query()->with('user')->find($customerId);

        if ($customer === null || $customer->user === null) {
            abort(404);
        }

        return $this->createShipment->executeForCustomer(
            $customer->user,
            $customer->id,
            $dto,
            $employee->id,
        );
    }
}
