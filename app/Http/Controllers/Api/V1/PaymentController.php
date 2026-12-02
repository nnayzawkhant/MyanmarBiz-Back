<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Payment\PaymentListRequest;
use App\Http\Requests\Api\V1\Payment\SubmitPaymentProofRequest;
use App\Http\Resources\Api\V1\Payment\PaymentResource;
use App\Http\Responses\ApiResponse;
use App\Models\Payment;
use App\Models\Shop;
use App\Services\Order\OrderService;
use App\Services\Payment\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class PaymentController extends Controller
{
    public function __construct(
        private readonly PaymentService $paymentService,
        private readonly OrderService $orderService,
    ) {}

    public function index(PaymentListRequest $request): JsonResponse
    {
        Gate::authorize('payment.viewAny');
        $payments = $this->paymentService->paginateCustomerPaymentsForShop(
            $request->user(),
            $this->currentShop($request),
            $request->validated(),
        );

        return ApiResponse::paginated(
            'Payments retrieved successfully.',
            $payments,
            fn (Payment $payment): array => $this->customerPaymentResource($payment, $request),
        );
    }

    public function show(Request $request, int $payment): JsonResponse
    {
        $payment = $this->paymentService->findCustomerPaymentForShop(
            $request->user(),
            $this->currentShop($request),
            $payment,
        );
        Gate::authorize('payment.view', $payment);

        return ApiResponse::success('Payment retrieved successfully.', [
            'payment' => $this->customerPaymentResource($payment, $request),
        ]);
    }

    public function submitProof(SubmitPaymentProofRequest $request, int $order): JsonResponse
    {
        $order = $this->orderService->findCustomerOrderForShop(
            $request->user(),
            $this->currentShop($request),
            $order,
        );
        Gate::authorize('payment.submitProofForOrder', $order);
        $payment = $this->paymentService->paymentForOrder($order);
        Gate::authorize('payment.submitProof', $payment);
        $payment = $this->paymentService->submitProof(
            $order,
            $request->user(),
            $request->file('file'),
            $request->validated(),
        );

        return ApiResponse::success(
            'Payment proof submitted successfully.',
            ['payment' => $this->customerPaymentResource($payment, $request)],
            status: 201,
        );
    }

    private function customerPaymentResource(Payment $payment, Request $request): array
    {
        $configuration = $this->paymentService->customerPaymentConfiguration($payment);
        $payment->setAttribute('customer_payment_method_label', $configuration['label']);
        $payment->setAttribute('customer_requires_proof', $configuration['requires_proof']);
        $payment->setAttribute('customer_payment_instructions', $configuration['instructions']);
        $payment->setAttribute('customer_can_submit_proof', $this->paymentService->customerCanSubmitProof($payment));

        return PaymentResource::make($payment)->resolve($request);
    }

    private function currentShop(Request $request): Shop
    {
        $resolution = $request->attributes->get('domain_resolution');
        $shop = is_array($resolution) ? ($resolution['shop'] ?? null) : null;

        if (! $shop instanceof Shop || $shop->status->value !== 'active') {
            throw new NotFoundHttpException('No active shop is configured for this host.');
        }

        return $shop;
    }
}
