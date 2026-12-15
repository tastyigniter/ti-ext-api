<?php

declare(strict_types=1);

namespace Igniter\Api\Http\Middleware;

use Closure;
use Igniter\Api\Classes\ApiManager;
use Igniter\Api\Exceptions;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Override;

class Authenticate extends \Illuminate\Auth\Middleware\Authenticate
{
    /**
     * Handle an incoming request.
     *
     * @param Request $request
     * @param Closure(Request):mixed $next
     * @param string ...$guards
     * @return mixed
     *
     * @throws Exceptions\AuthenticationException
     */
    #[Override]
    public function handle($request, Closure $next, ...$guards)
    {
        // Actions open to guests or to all answer without a token. A token sent is still checked.
        if (!$request->bearerToken() && resolve(ApiManager::class)->currentActionIsPublic()) {
            return $next($request);
        }

        try {
            $guard = config('igniter-api.guard');

            if (!empty($guard)) {
                $guards[] = $guard;
            }

            return parent::handle($request, $next, ...$guards);
        } catch (AuthenticationException $e) {
            throw new Exceptions\AuthenticationException('Unauthenticated.', $e->guards());
        }
    }

    /**
     * API requests answer with a 401, never a redirect to a login page, so the app-wide
     * guest redirect (set by the user extension) is not resolved here.
     */
    #[Override]
    protected function redirectTo(Request $request): ?string
    {
        return null;
    }
}
