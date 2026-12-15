<?php

declare(strict_types=1);

namespace Igniter\Api\ApiResources;

use Igniter\Api\ApiResources\Repositories\OrderRepository;
use Igniter\Api\ApiResources\Requests\OrderRequest;
use Igniter\Api\ApiResources\Requests\OrderTotalsRequest;
use Igniter\Api\ApiResources\Requests\StatusRequest;
use Igniter\Api\ApiResources\Transformers\OrderTransformer;
use Igniter\Api\Classes\ApiController;
use Igniter\Api\Classes\OrderTotalsCalculator;
use Igniter\Api\Exceptions\ValidationHttpException;
use Igniter\Api\Http\Actions\RestController;
use Igniter\Cart\Classes\StatusWorkflowManager;
use Igniter\Cart\Models\Order;
use Igniter\Coupons\Models\CouponHistory;
use Igniter\Flame\Exception\ApplicationException;
use Igniter\Local\Models\Location;
use Igniter\User\Models\Address;
use Igniter\User\Models\Customer;
use Igniter\User\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Orders API Controller
 */
class Orders extends ApiController
{
    public array $implement = [RestController::class];

    public $restConfig = [
        'actions' => [
            'index' => [
                'pageLimit' => 20,
            ],
            'store' => [],
            'show' => [],
            'update' => [],
            'destroy' => [],
            'updateStatus' => [],
            'accept' => [],
            'reject' => [],
            'totals' => [],
        ],
        'request' => OrderRequest::class,
        'repository' => OrderRepository::class,
        'transformer' => OrderTransformer::class,
    ];

    protected string|array $requiredAbilities = ['orders:*'];

    /**
     * Server-side priced lines and totals for a customer order, see restBeforeCreate().
     *
     * @var array{order_total: float, order_menus: list<array<string, mixed>>, order_totals: list<array<string, mixed>>}|null
     */
    protected ?array $customerOrderTotals = null;

    public function updateStatus(StatusRequest $request, int $orderId): Response
    {
        $this->authorizeStaffOnly();

        $data = $request->validated();

        $order = app(OrderRepository::class)->find($orderId);

        $data['staff_id'] = $this->user()->getKey();

        $order->updateOrderStatus((int) $data['status_id'], array_only($data, ['comment', 'notify', 'staff_id']));

        $response = $this->fractal()
            ->item($order->refresh())
            ->transformWith(new OrderTransformer)
            ->withResourceName('orders')
            ->toArray();

        return response()->json($response);
    }

    public function accept(Request $request, int|string $orderId): array|Response
    {
        $this->authorizeStaffOnly();

        $manager = resolve(StatusWorkflowManager::class);
        $userId = $this->user()?->getKey();
        $userId = $userId !== null ? (int)$userId : null;

        if (!$manager->isEnabledFor($userId)) {
            return response()->json(['message' => lang('igniter.cart::default.orders.alert_workflow_unavailable')], 403);
        }

        $order = $this->findOrderForStaff($orderId);
        if (!$order instanceof Order) {
            return response()->json(['message' => lang('igniter.cart::default.orders.alert_order_not_found')], 404);
        }

        try {
            $order = $manager->accept($order, $request->integer('minutes'), $userId);
        } catch (ApplicationException $ex) {
            return response()->json(['message' => $ex->getMessage()], 422);
        }

        return $this->orderResponse($order);
    }

    public function reject(Request $request, int|string $orderId): array|Response
    {
        $this->authorizeStaffOnly();

        $manager = resolve(StatusWorkflowManager::class);
        $userId = $this->user()?->getKey();
        $userId = $userId !== null ? (int)$userId : null;

        if (!$manager->isEnabledFor($userId)) {
            return response()->json(['message' => lang('igniter.cart::default.orders.alert_workflow_unavailable')], 403);
        }

        $order = $this->findOrderForStaff($orderId);
        if (!$order instanceof Order) {
            return response()->json(['message' => lang('igniter.cart::default.orders.alert_order_not_found')], 404);
        }

        try {
            $order = $manager->reject(
                $order,
                $request->string('reason_code')->toString(),
                $userId,
            );
        } catch (ApplicationException $ex) {
            return response()->json(['message' => $ex->getMessage()], 422);
        }

        return $this->orderResponse($order);
    }

    /**
     * Status changes are staff actions. Customer tokens carry the `orders:*`
     * ability by default, so the ability check alone does not keep them out.
     */
    protected function authorizeStaffOnly(): void
    {
        throw_unless(
            $this->user() instanceof User,
            new AccessDeniedHttpException('Customers are not allowed to update order status.')
        );
    }

    /**
     * Finds the order through the repository, so the staff member's location and
     * assignee scopes apply. Orders outside them are reported as not found.
     */
    protected function findOrderForStaff(int|string $orderId): ?Order
    {
        if (!is_numeric($orderId)) {
            return null;
        }

        try {
            /** @var Order $order */
            $order = app(OrderRepository::class)->find((int)$orderId);
        } catch (NotFoundHttpException) {
            return null;
        }

        return $order;
    }

    public function totals(OrderTotalsRequest $request): array|Response
    {
        $data = $request->validated();

        try {
            $result = resolve(OrderTotalsCalculator::class)->calculate(
                (int)$data['location_id'],
                (string)$data['order_type'],
                (array)$data['order_menus'],
                isset($data['coupon']) ? (string)$data['coupon'] : null,
                isset($data['tip']) ? (float)$data['tip'] : null,
                (bool)($data['tip_custom'] ?? false),
                $this->user() instanceof Customer ? $this->user() : null,
            );
        } catch (ApplicationException $ex) {
            return response()->json(['message' => $ex->getMessage()], 422);
        }

        return [
            'data' => [
                'type' => 'order_totals',
                'id' => 'totals',
                'attributes' => $result,
            ],
        ];
    }

    /**
     * Customers may not set prices: their order lines and totals are rebuilt from
     * the menu, options, coupon and tip before the order is saved, and a line that
     * cannot be ordered rejects the whole request.
     */
    public function restBeforeCreate($model): void
    {
        $this->customerOrderTotals = null;

        if ($this->user() instanceof User) {
            return;
        }

        try {
            $this->customerOrderTotals = resolve(OrderTotalsCalculator::class)->calculate(
                request()->integer('location_id'),
                request()->string('order_type')->toString(),
                (array)request()->input('order_menus', []),
                request()->filled('coupon') ? request()->string('coupon')->toString() : null,
                request()->filled('tip') ? (float)request()->input('tip') : null,
                request()->boolean('tip_custom'),
                $this->user() instanceof Customer ? $this->user() : null,
            );
        } catch (ApplicationException $ex) {
            throw new ValidationHttpException(['order_menus' => [$ex->getMessage()]], $ex);
        }

        if ($this->user() instanceof Customer) {
            $model->address_id = $this->resolveCustomerOrderAddressId($this->user());
        }
    }

    /**
     * A customer's delivery order uses their own saved address (OrderRequest checks the
     * owner) or a new address created for them from the submitted fields, which also
     * becomes their default address, as at checkout. Other order types have no address.
     */
    protected function resolveCustomerOrderAddressId(Customer $customer): ?int
    {
        if (request()->input('order_type') !== Location::DELIVERY) {
            return null;
        }

        if (request()->filled('address_id')) {
            return request()->integer('address_id');
        }

        $address = Address::create(array_merge(
            array_only((array)request()->input('address', []), ['address_1', 'address_2', 'city', 'state', 'postcode', 'country_id']),
            ['customer_id' => $customer->getKey()],
        ));

        if ($customer->address_id != $address->getKey()) {
            $customer->address_id = $address->getKey();
            $customer->saveQuietly();
        }

        return $address->getKey();
    }

    public function restAfterSave($model): void
    {
        if ($this->user() instanceof User) {
            $orderMenus = (array)request()->input('order_menus', []);
            $orderTotals = (array)request()->input('order_totals', []);
        } else {
            $orderMenus = $this->customerOrderTotals['order_menus'] ?? [];
            $orderTotals = $this->customerOrderTotals['order_totals'] ?? [];
        }

        if ($orderMenus !== []) {
            $model->addOrderMenus(json_decode(json_encode($orderMenus)));

            $total_items = 0;
            foreach ($orderMenus as $menuItem) {
                $total_items += $menuItem['qty'];
            }

            $model->total_items = $total_items;
        }

        if ($orderTotals !== []) {
            $model->addOrderTotals(json_decode(json_encode($orderTotals), true));
        }

        // Order status and payment state are staff actions.
        if (!$this->user() instanceof User) {
            $this->logCustomerOrderCoupon($model);

            return;
        }

        if ($orderStatus = request()->input('status_id', false)) {
            $model->updateOrderStatus($orderStatus, ['comment' => request()->input('status_comment')]);
        }

        // OrderRequest keeps `processed` out of the saved attributes, so the
        // order is not processed yet and its payment side effects run here.
        if (request()->boolean('processed') || request()->boolean('is_processed')) {
            $model->markAsPaymentProcessed();
        }
    }

    /**
     * Records the coupon used on a customer order, as checkout does, so the coupon's
     * redemption limits count it. The order is removed when the coupon has reached
     * its limit by the time the order is saved.
     */
    protected function logCustomerOrderCoupon(Order $order): void
    {
        $couponCode = request()->filled('coupon') ? trim(request()->string('coupon')->toString()) : '';
        if ($couponCode === '' || !class_exists(CouponHistory::class)) {
            return;
        }

        $order->unsetRelation('totals');
        $couponTotal = $order->getOrderTotals()->firstWhere('code', 'coupon');
        if (!$couponTotal) {
            return;
        }

        try {
            CouponHistory::createHistory($couponTotal, $order, $couponCode);
        } catch (ApplicationException $ex) {
            $order->delete();

            throw new ValidationHttpException(['coupon' => [$ex->getMessage()]], $ex);
        }
    }

    protected function orderResponse(Order $order): array
    {
        return $this->fractal()
            ->item($order)
            ->transformWith(new OrderTransformer)
            ->parseIncludes(['status', 'payment_method'])
            ->withResourceName('orders')
            ->toArray();
    }
}
