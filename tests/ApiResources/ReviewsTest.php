<?php

declare(strict_types=1);

namespace Igniter\Api\Tests\ApiResources;

use Igniter\Admin\Models\Status;
use Igniter\Api\Models\Token;
use Igniter\Cart\Models\Order;
use Igniter\Local\Models\Location;
use Igniter\Local\Models\Review;
use Igniter\Local\Models\ReviewSettings;
use Igniter\Reservation\Models\Reservation;
use Igniter\User\Models\Customer;
use Igniter\User\Models\User;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

it('returns all reviews', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['reviews:*']);
    Review::factory()->count(3)->create();
    $review = Review::first();

    $this
        ->get(route('igniter.api.reviews.index'))
        ->assertOk()
        ->assertJsonPath('data.0.id', (string)$review->getKey())
        ->assertJsonPath('data.0.attributes.author', $review->author);
});

it('shows a review', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['reviews:*']);
    $review = Review::factory()->create();

    $this
        ->get(route('igniter.api.reviews.show', [$review->getKey()]))
        ->assertOk()
        ->assertJsonPath('data.id', (string)$review->getKey())
        ->assertJsonPath('data.attributes.author', $review->author);
});

it('shows a review with location relationship', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['reviews:*']);
    $review = Review::factory()->create();
    $review->location()->associate($reviewLocation = Location::factory()->create())->save();

    $this
        ->get(route('igniter.api.reviews.show', [$review->getKey()]).'?'.
            http_build_query(['include' => 'location']))
        ->assertOk()
        ->assertJsonPath('data.relationships.location.data.type', 'locations')
        ->assertJsonPath('included.0.id', (string)$reviewLocation->getKey())
        ->assertJsonPath('included.0.attributes.location_name', $reviewLocation->location_name);
});

it('shows a review with customer relationship', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['reviews:*']);
    $review = Review::factory()->create();
    $review->customer()->associate($reviewCustomer = Customer::factory()->create())->save();

    $this
        ->get(route('igniter.api.reviews.show', [$review->getKey()]).'?'.
            http_build_query(['include' => 'customer']))
        ->assertOk()
        ->assertJsonPath('data.relationships.customer.data.type', 'customers')
        ->assertJsonPath('included.0.id', (string)$reviewCustomer->getKey())
        ->assertJsonPath('included.0.attributes.first_name', $reviewCustomer->first_name);
});

it('creates a review', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['reviews:*']);

    $order = Order::factory()->create();

    $this
        ->post(route('igniter.api.reviews.store'), [
            'location_id' => 1,
            'customer_id' => 1,
            'reviewable_id' => $order->getKey(),
            'reviewable_type' => $order->getMorphClass(),
            'author' => 'Test User',
            'quality' => 5,
            'delivery' => 5,
            'service' => 5,
            'review_text' => 'This is a test review',
            'review_status' => 1,
        ])
        ->assertCreated()
        ->assertJsonPath('data.attributes.author', 'Test User');
});

it('updates a review', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['reviews:*']);

    $order = Order::factory()->create();
    $review = Review::factory()->create([
        'reviewable_id' => $order->getKey(),
        'reviewable_type' => $order->getMorphClass(),
    ]);

    $this
        ->put(route('igniter.api.reviews.update', [$review->getKey()]), [
            'location_id' => 1,
            'customer_id' => 1,
            'reviewable_id' => $order->getKey(),
            'reviewable_type' => $order->getMorphClass(),
            'quality' => 4,
            'delivery' => 4,
            'service' => 4,
            'review_text' => 'This is an updated test review',
            'review_status' => 0,
        ])
        ->assertOk()
        ->assertJsonPath('data.attributes.quality', 4)
        ->assertJsonPath('data.attributes.review_text', 'This is an updated test review');
});

it('deletes a review', function(): void {
    Sanctum::actingAs(User::factory()->superUser()->create(), ['reviews:*']);
    $review = Review::factory()->create();

    $this
        ->delete(route('igniter.api.reviews.destroy', [$review->getKey()]))
        ->assertNoContent();

    $this->assertNull(Review::find($review->getKey()));
});

function completedOrderFor(Customer $customer): Order
{
    $status = Status::factory()->create();
    setting()->set(['completed_order_status' => [$status->getKey()]]);
    $order = Order::factory()->create([
        'processed' => 1,
        'location_id' => 1,
        'customer_id' => $customer->getKey(),
        'first_name' => 'Order',
        'last_name' => 'Owner',
    ]);
    $order->updateOrderStatus($status->getKey());

    return $order;
}

function customerReviewPayload(Order|Reservation $reviewable, array $overrides = []): array
{
    return array_merge([
        'reviewable_id' => $reviewable->getKey(),
        'reviewable_type' => $reviewable->getMorphClass(),
        'quality' => 5,
        'delivery' => 4,
        'service' => 3,
        'review_text' => 'Lovely meal',
    ], $overrides);
}

it('creates a customer review on their own completed order with server-set fields', function(): void {
    ReviewSettings::set(['allow_reviews' => true, 'approve_reviews' => false]);
    $customer = Sanctum::actingAs(Customer::factory()->create(), ['reviews:*']);
    $order = completedOrderFor($customer);

    $this
        ->post(route('igniter.api.reviews.store'), customerReviewPayload($order, [
            'location_id' => 999,
            'customer_id' => 999,
            'author' => 'Someone Else',
            'review_status' => 1,
        ]))
        ->assertCreated()
        ->assertJsonPath('data.attributes.author', 'Order Owner')
        ->assertJsonPath('data.attributes.location_id', 1)
        ->assertJsonPath('data.attributes.customer_id', $customer->getKey());

    $review = Review::query()->whereReviewable($order)->sole();
    expect($review->review_status)->not->toBeTrue()
        ->and($review->author)->toBe('Order Owner')
        ->and($review->location_id)->toBe(1)
        ->and($review->customer_id)->toBe($customer->getKey());
});

it('auto-approves a customer review only when the store approves reviews', function(): void {
    ReviewSettings::set(['allow_reviews' => true, 'approve_reviews' => true]);
    $customer = Sanctum::actingAs(Customer::factory()->create(), ['reviews:*']);
    $order = completedOrderFor($customer);

    $this
        ->post(route('igniter.api.reviews.store'), customerReviewPayload($order, ['review_status' => 0]))
        ->assertCreated()
        ->assertJsonPath('data.attributes.review_status', true);
});

it('creates a customer review on their own completed reservation', function(): void {
    ReviewSettings::set(['allow_reviews' => true, 'approve_reviews' => false]);
    $customer = Sanctum::actingAs(Customer::factory()->create(), ['reviews:*']);
    $status = Status::factory()->create();
    setting()->set(['confirmed_reservation_status' => $status->getKey()]);
    $reservation = Reservation::factory()->create(['customer_id' => $customer->getKey(), 'location_id' => 1]);
    $reservation->addStatusHistory($status);

    $this
        ->post(route('igniter.api.reviews.store'), customerReviewPayload($reservation))
        ->assertCreated()
        ->assertJsonPath('data.attributes.customer_id', $customer->getKey());
});

it('does not let a customer review another customer order', function(): void {
    ReviewSettings::set(['allow_reviews' => true, 'approve_reviews' => true]);
    $order = completedOrderFor(Customer::factory()->create());
    Sanctum::actingAs(Customer::factory()->create(), ['reviews:*']);

    $this
        ->post(route('igniter.api.reviews.store'), customerReviewPayload($order, [
            'location_id' => 1,
            'author' => 'Order Owner',
            'review_status' => 1,
        ]))
        ->assertUnprocessable()
        ->assertJsonPath('errors.reviewable_id.0', lang('igniter.api::default.reviews.alert_reviewable_not_found'));

    expect(Review::query()->whereReviewable($order)->exists())->toBeFalse();
});

it('does not let a customer review a guest order', function(): void {
    ReviewSettings::set(['allow_reviews' => true]);
    $order = Order::factory()->create(['customer_id' => null]);
    Sanctum::actingAs(Customer::factory()->create(), ['reviews:*']);

    $this
        ->post(route('igniter.api.reviews.store'), customerReviewPayload($order))
        ->assertUnprocessable();

    expect(Review::query()->whereReviewable($order)->exists())->toBeFalse();
});

it('does not let a customer review their order before it is completed', function(): void {
    ReviewSettings::set(['allow_reviews' => true]);
    $customer = Sanctum::actingAs(Customer::factory()->create(), ['reviews:*']);
    $order = Order::factory()->create(['customer_id' => $customer->getKey()]);

    $this
        ->post(route('igniter.api.reviews.store'), customerReviewPayload($order))
        ->assertUnprocessable()
        ->assertJsonPath('errors.reviewable_id.0', lang('igniter.local::default.review.alert_review_status_history'));

    expect(Review::query()->whereReviewable($order)->exists())->toBeFalse();
});

it('does not let a customer review the same order twice', function(): void {
    ReviewSettings::set(['allow_reviews' => true]);
    $customer = Sanctum::actingAs(Customer::factory()->create(), ['reviews:*']);
    $order = completedOrderFor($customer);

    $this->post(route('igniter.api.reviews.store'), customerReviewPayload($order))->assertCreated();

    $this
        ->post(route('igniter.api.reviews.store'), customerReviewPayload($order))
        ->assertUnprocessable()
        ->assertJsonPath('errors.reviewable_id.0', lang('igniter.local::default.review.alert_review_duplicate'));

    expect(Review::query()->whereReviewable($order)->count())->toBe(1);
});

it('does not let a customer leave a review when reviews are disabled', function(): void {
    ReviewSettings::set(['allow_reviews' => false]);
    $customer = Sanctum::actingAs(Customer::factory()->create(), ['reviews:*']);
    $order = completedOrderFor($customer);

    $this
        ->post(route('igniter.api.reviews.store'), customerReviewPayload($order))
        ->assertUnprocessable()
        ->assertJsonPath('errors.reviewable_id.0', lang('igniter.local::default.review.alert_review_disabled'));

    expect(Review::query()->whereReviewable($order)->exists())->toBeFalse();
});

it('still validates the ratings and text on a customer review', function(): void {
    ReviewSettings::set(['allow_reviews' => true]);
    $customer = Sanctum::actingAs(Customer::factory()->create(), ['reviews:*']);
    $order = completedOrderFor($customer);

    $this
        ->post(route('igniter.api.reviews.store'), customerReviewPayload($order, ['quality' => 9, 'review_text' => '']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['quality', 'review_text']);
});

it('does not let a customer token update or delete a review', function(string $method, string $routeName): void {
    $customer = Customer::factory()->create(['is_activated' => true, 'status' => true]);
    $token = Token::createToken($customer, 'mobile', ['reviews:*'])->plainTextToken;
    $review = Review::factory()->create(['customer_id' => $customer->getKey(), 'review_status' => false]);

    $this->withToken($token)
        ->json($method, route($routeName, [$review->getKey()]), ['review_status' => 1])
        ->assertForbidden();

    expect(Review::find($review->getKey()))->not->toBeNull()
        ->review_status->toBeFalse();
})->with([
    'update' => ['PATCH', 'igniter.api.reviews.update'],
    'delete' => ['DELETE', 'igniter.api.reviews.destroy'],
]);

it('does not write to the customer or location nested in a review', function(): void {
    $customer = Customer::factory()->create();
    $location = Location::factory()->create();
    $review = Review::factory()->create(['customer_id' => $customer->getKey(), 'location_id' => $location->getKey()]);
    $order = Order::factory()->create();
    Sanctum::actingAs(User::factory()->superUser()->create(), ['reviews:*']);

    $this
        ->patch(route('igniter.api.reviews.update', [$review->getKey()]), [
            'reviewable_type' => 'orders',
            'reviewable_id' => $order->getKey(),
            'location_id' => $location->getKey(),
            'customer_id' => $customer->getKey(),
            'author' => 'Changed Author',
            'quality' => 4,
            'delivery' => 4,
            'service' => 4,
            'review_text' => 'Changed text',
            'review_status' => true,
            'customer' => ['email' => 'attacker@example.com', 'password' => 'NewPassw0rd!'],
            'location' => ['location_telephone' => '555'],
        ])
        ->assertOk();

    expect($review->fresh()->review_text)->toBe('Changed text')
        ->and($customer->fresh())
        ->email->toBe($customer->email)
        ->password->toBe($customer->fresh()->password)
        ->and(Hash::check('NewPassw0rd!', $customer->fresh()->password))->toBeFalse()
        ->and($location->fresh()->location_telephone)->toBe($location->location_telephone);
});
