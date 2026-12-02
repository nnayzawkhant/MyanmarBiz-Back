<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Customer\CustomerAddressRequest;
use App\Http\Requests\Api\V1\Customer\CustomerListRequest;
use App\Http\Requests\Api\V1\Customer\CustomerNoteRequest;
use App\Http\Requests\Api\V1\Customer\CustomerRequest;
use App\Http\Requests\Api\V1\Customer\CustomerTagRequest;
use App\Http\Resources\Api\V1\Customer\CustomerAddressResource;
use App\Http\Resources\Api\V1\Customer\CustomerNoteResource;
use App\Http\Resources\Api\V1\Customer\CustomerResource;
use App\Http\Resources\Api\V1\Customer\CustomerTagResource;
use App\Http\Responses\ApiResponse;
use App\Models\ShopCustomer;
use App\Services\Customer\CustomerService;
use App\Services\Tenant\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class CustomerController extends Controller
{
    public function __construct(
        private readonly CustomerService $customerService,
        private readonly TenantContext $tenantContext,
    ) {}

    public function index(CustomerListRequest $request): JsonResponse
    {
        Gate::authorize('customers.view', $this->tenantContext->currentShop());
        $customers = $this->customerService->paginate($request->validated());

        return ApiResponse::paginated(
            'Customers retrieved successfully.',
            $customers,
            static fn (ShopCustomer $customer): array => CustomerResource::make($customer)->resolve($request),
        );
    }

    public function summary(): JsonResponse
    {
        Gate::authorize('customers.view', $this->tenantContext->currentShop());

        return ApiResponse::success(
            'Customer summary retrieved successfully.',
            $this->customerService->summary(),
        );
    }

    public function store(CustomerRequest $request): JsonResponse
    {
        Gate::authorize('customers.manage', $this->tenantContext->currentShop());
        $customer = $this->customerService->create($request->validated());

        return ApiResponse::success(
            'Customer created successfully.',
            ['customer' => CustomerResource::make($customer)->resolve($request)],
            status: 201,
        );
    }

    public function show(int $customer): JsonResponse
    {
        $customer = $this->customerService->find($customer);
        Gate::authorize('view', $customer);

        return ApiResponse::success('Customer retrieved successfully.', [
            'customer' => CustomerResource::make($customer)->resolve(request()),
        ]);
    }

    public function update(CustomerRequest $request, int $customer): JsonResponse
    {
        $customer = $this->customerService->find($customer);
        Gate::authorize('update', $customer);
        $customer = $this->customerService->update($customer, $request->validated());

        return ApiResponse::success('Customer updated successfully.', [
            'customer' => CustomerResource::make($customer)->resolve($request),
        ]);
    }

    public function addresses(int $customer): JsonResponse
    {
        $customer = $this->customerService->find($customer);
        Gate::authorize('view', $customer);

        return ApiResponse::success('Customer addresses retrieved successfully.', [
            'addresses' => CustomerAddressResource::collection(
                $this->customerService->addresses($customer),
            )->resolve(request()),
        ]);
    }

    public function storeAddress(CustomerAddressRequest $request, int $customer): JsonResponse
    {
        $customer = $this->customerService->find($customer);
        Gate::authorize('update', $customer);
        $address = $this->customerService->createAddress($customer, $request->validated());

        return ApiResponse::success(
            'Customer address created successfully.',
            ['address' => CustomerAddressResource::make($address)->resolve($request)],
            status: 201,
        );
    }

    public function updateAddress(
        CustomerAddressRequest $request,
        int $customer,
        int $address,
    ): JsonResponse {
        $customer = $this->customerService->find($customer);
        Gate::authorize('update', $customer);
        $address = $this->customerService->updateAddress(
            $customer,
            $address,
            $request->validated(),
        );

        return ApiResponse::success('Customer address updated successfully.', [
            'address' => CustomerAddressResource::make($address)->resolve($request),
        ]);
    }

    public function destroyAddress(int $customer, int $address): JsonResponse
    {
        $customer = $this->customerService->find($customer);
        Gate::authorize('update', $customer);
        $this->customerService->deleteAddress($customer, $address);

        return ApiResponse::success('Customer address deleted successfully.');
    }

    public function tags(int $customer): JsonResponse
    {
        $customer = $this->customerService->find($customer);
        Gate::authorize('view', $customer);

        return ApiResponse::success('Customer tags retrieved successfully.', [
            'tags' => CustomerTagResource::collection(
                $this->customerService->tags($customer),
            )->resolve(request()),
        ]);
    }

    public function storeTag(CustomerTagRequest $request, int $customer): JsonResponse
    {
        $customer = $this->customerService->find($customer);
        Gate::authorize('update', $customer);
        $tag = $this->customerService->createTag($customer, $request->validated());

        return ApiResponse::success(
            'Customer tag created successfully.',
            ['tag' => CustomerTagResource::make($tag)->resolve($request)],
            status: 201,
        );
    }

    public function updateTag(CustomerTagRequest $request, int $customer, int $tag): JsonResponse
    {
        $customer = $this->customerService->find($customer);
        Gate::authorize('update', $customer);
        $tag = $this->customerService->updateTag($customer, $tag, $request->validated());

        return ApiResponse::success('Customer tag updated successfully.', [
            'tag' => CustomerTagResource::make($tag)->resolve($request),
        ]);
    }

    public function destroyTag(int $customer, int $tag): JsonResponse
    {
        $customer = $this->customerService->find($customer);
        Gate::authorize('update', $customer);
        $this->customerService->deleteTag($customer, $tag);

        return ApiResponse::success('Customer tag deleted successfully.');
    }

    public function notes(int $customer): JsonResponse
    {
        $customer = $this->customerService->find($customer);
        Gate::authorize('view', $customer);

        return ApiResponse::success('Customer notes retrieved successfully.', [
            'notes' => CustomerNoteResource::collection(
                $this->customerService->notes($customer),
            )->resolve(request()),
        ]);
    }

    public function storeNote(CustomerNoteRequest $request, int $customer): JsonResponse
    {
        $customer = $this->customerService->find($customer);
        Gate::authorize('update', $customer);
        $note = $this->customerService->createNote(
            $customer,
            $request->validated('note'),
            $request->user(),
        );

        return ApiResponse::success(
            'Customer note created successfully.',
            ['note' => CustomerNoteResource::make($note)->resolve($request)],
            status: 201,
        );
    }

    public function destroyNote(int $customer, int $note): JsonResponse
    {
        $customer = $this->customerService->find($customer);
        Gate::authorize('update', $customer);
        $this->customerService->deleteNote($customer, $note);

        return ApiResponse::success('Customer note deleted successfully.');
    }
}
