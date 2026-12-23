<?php

namespace App\Features\Customers\Presentation\Http\Controllers;

use App\Features\Customers\Application\DTOs\UpdateCustomerDTO;
use App\Features\Customers\Application\Services\CustomerService;
use App\Features\Customers\Presentation\Http\Requests\UpdateCustomerProfileRequest;
use App\Features\Customers\Presentation\Http\Resources\CustomerResource;
use App\Features\Users\Application\Services\CustomerPersonalDataGuard;
use App\Features\Users\Application\Services\IdentityImageStorage;
use App\Features\Users\Infrastructure\Persistence\Mappers\UserMapper;
use App\Features\Users\Presentation\Http\Resources\UserResource;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

class CustomerProfileController extends Controller
{
    public function __construct(
        private readonly CustomerService $customerService,
        private readonly IdentityImageStorage $identityImages = new IdentityImageStorage,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $customer = $this->customerService->findOrCreateForUser($user->id);

        return response()->json([
            'user' => new UserResource(UserMapper::toEntity($user->load('customer'))),
            'customer' => new CustomerResource($customer),
        ]);
    }

    /**
     * The customer edits his own account — personal fields and his
     * customer record together (Ahmed, 2026-12-23) — only BEFORE
     * the system admin confirms his account; after confirmation his
     * personal data and residence city/district are locked even
     * against himself (password and saved-address text stay open).
     * Nobody else can do this for him; role/status/protection are
     * not his to set.
     */
    public function update(UpdateCustomerProfileRequest $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validated();

        $customer = $this->customerService->findOrCreateForUser($user->id);
        CustomerPersonalDataGuard::assertProfileSelfEditAllowed($user, $customer, $validated);

        $personal = array_intersect_key($validated, array_flip([
            'full_name', 'gender', 'identity_type', 'identity_number',
            'identity_front_image', 'identity_back_image', 'identity_expiry_date',
        ]));

        foreach (['identity_front_image', 'identity_back_image'] as $field) {
            if (($personal[$field] ?? null) instanceof UploadedFile) {
                $personal[$field] = $this->identityImages->store($personal[$field]);
            }
        }

        $personal = array_filter($personal, static fn (mixed $value): bool => $value !== null);

        if ($personal !== []) {
            $user->forceFill($personal)->save();
        }

        $updated = $this->customerService->update($customer->id, UpdateCustomerDTO::toDto($validated));

        return response()->json([
            'user' => new UserResource(UserMapper::toEntity($user->fresh()->load('customer'))),
            'customer' => new CustomerResource($updated),
            'message' => 'Profile updated successfully.',
        ]);
    }
}
