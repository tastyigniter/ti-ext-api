<?php

declare(strict_types=1);

namespace Igniter\Api\ApiResources;

use Igniter\Api\ApiResources\Repositories\ReviewRepository;
use Igniter\Api\ApiResources\Requests\ReviewRequest;
use Igniter\Api\ApiResources\Transformers\ReviewTransformer;
use Igniter\Api\Classes\ApiController;
use Igniter\Api\Exceptions\ValidationHttpException;
use Igniter\Api\Http\Actions\RestController;
use Igniter\Flame\Database\Model;
use Igniter\Flame\Exception\ApplicationException;
use Igniter\Local\Models\Review;
use Igniter\Local\Models\ReviewSettings;
use Igniter\User\Models\Customer;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reviews API Controller
 */
class Reviews extends ApiController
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
        ],
        'request' => ReviewRequest::class,
        'repository' => ReviewRepository::class,
        'transformer' => ReviewTransformer::class,
    ];

    protected string|array $requiredAbilities = ['reviews:*'];

    public function store(): Response
    {
        $customer = $this->user();
        if (!$customer instanceof Customer) {
            return $this->asExtension('RestController')->store();
        }

        try {
            $data = app()->make(ReviewRequest::class)->validated();
        } catch (ValidationException $ex) {
            throw new ValidationHttpException($ex->errors(), $ex);
        }

        throw_unless(ReviewSettings::allowReviews(), new ValidationHttpException([
            'reviewable_id' => [lang('igniter.local::default.review.alert_review_disabled')],
        ]));

        throw_unless($reviewable = $this->findCustomerReviewable($customer, $data), new ValidationHttpException([
            'reviewable_id' => [lang('igniter.api::default.reviews.alert_reviewable_not_found')],
        ]));

        try {
            $review = Review::leaveReview($reviewable, array_only($data, ['quality', 'delivery', 'service', 'review_text']));
        } catch (ApplicationException $ex) {
            throw new ValidationHttpException(['reviewable_id' => [$ex->getMessage()]], $ex);
        }

        $response = $this->fractal()
            ->item(resolve(ReviewRepository::class)->find($review->getKey()))
            ->transformWith(new ReviewTransformer)
            ->withResourceName('reviews')
            ->toArray();

        return response()->json($response)->setStatusCode(201);
    }

    protected function findCustomerReviewable(Customer $customer, array $data): ?Model
    {
        $modelClass = Review::$relatedSaleTypes[$data['reviewable_type']] ?? null;
        if (!is_string($modelClass)) {
            return null;
        }

        /** @var Model|null $reviewable */
        $reviewable = $modelClass::query()
            ->where('customer_id', $customer->getKey())
            ->find($data['reviewable_id']);

        return $reviewable;
    }
}
