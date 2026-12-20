<?php

declare(strict_types=1);

namespace Igniter\Api\Http\Middleware;

use Closure;
use Igniter\Api\Classes\ApiManager;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Refuses a resource route whose action is not enabled now. Routes are built for every
 * action an extension registers, so admins can enable and disable actions at any time.
 */
class EnsureActionIsEnabled
{
    /**
     * @param Closure(Request):mixed $next
     */
    public function handle(Request $request, Closure $next): mixed
    {
        throw_unless(resolve(ApiManager::class)->currentActionIsEnabled(), new NotFoundHttpException);

        return $next($request);
    }
}
