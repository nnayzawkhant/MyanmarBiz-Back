<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Http\Controllers\Api\V1\FileController;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Payment\RejectPaymentRequest;
use App\Http\Requests\Api\V1\Payment\VerifyPaymentRequest;
use App\Http\Resources\Api\V1\Payment\PaymentResource;
use App\Http\Responses\ApiResponse;
use App\Services\Payment\PaymentService;
use App\Services\Tenant\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PaymentController extends Controller
{
    public function __construct(
        private readonly PaymentService $paymentService,
        private readonly TenantContext $tenantContext,
        private readonly FileController $fileController,
    ) {}

    public function proof(Request $request, int $payment): StreamedResponse|RedirectResponse
    {
        $payment = $this->paymentService->findShopPayment($this->tenantContext->currentShop(), $payment);
        Gate::authorize('payment.shopViewProof', $payment);
        $proof = $payment->proofs->first();
        abort_unless($proof?->file, 404, 'No payment proof has been submitted.');

        return $this->fileController->show($request, $proof->file);
    }

    public function show(Request $request, int $payment): JsonResponse
    {
        $payment = $this->paymentService->findShopPayment($this->tenantContext->currentShop(), $payment);
        Gate::authorize('payment.shopView', $payment);
        $configuration = $this->paymentService->customerPaymentConfiguration($payment);
        $payment->setAttribute('customer_payment_method_label', $configuration['label']);
        $payment->setAttribute('customer_requires_proof', $configuration['requires_proof']);
        $payment->setAttribute('customer_payment_instructions', $configuration['instructions']);

        return ApiResponse::success('Payment retrieved successfully.', [
            'payment' => PaymentResource::make($payment)->resolve($request),
        ]);
    }

    public function verify(VerifyPaymentRequest $request, int $payment): JsonResponse
    {
        $payment = $this->paymentService->findShopPayment($this->tenantContext->currentShop(), $payment);
        Gate::authorize('payment.verify', $payment);
        $payment = $this->paymentService->verify($payment, $request->user(), $request->validated('note'));

        return ApiResponse::success('Payment proof verified successfully.', [
            'payment' => PaymentResource::make($payment)->resolve($request),
        ]);
    }

    public function reject(RejectPaymentRequest $request, int $payment): JsonResponse
    {
        $payment = $this->paymentService->findShopPayment($this->tenantContext->currentShop(), $payment);
        Gate::authorize('payment.verify', $payment);
        $payment = $this->paymentService->reject(
            $payment,
            $request->user(),
            $request->validated('reason'),
        );

        return ApiResponse::success('Payment proof rejected.', [
            'payment' => PaymentResource::make($payment)->resolve($request),
        ]);
    }

    public function collectCashOnDelivery(Request $request, int $payment): JsonResponse
    {
        $payment = $this->paymentService->findShopPayment($this->tenantContext->currentShop(), $payment);
        Gate::authorize('payment.verify', $payment);
        $payment = $this->paymentService->collectCashOnDelivery($payment, $request->user());

        return ApiResponse::success('Cash-on-delivery payment collected successfully.', [
            'payment' => PaymentResource::make($payment)->resolve($request),
        ]);
    }
}
