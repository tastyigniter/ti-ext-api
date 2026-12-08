<?php

declare(strict_types=1);

namespace Igniter\Api\Http\Controllers;

use Igniter\Api\Classes\ApiManager;
use Igniter\Api\Models\Token;
use Igniter\User\Auth\CustomerGuard;
use Igniter\User\Auth\UserGuard;
use Igniter\User\Models\Customer;
use Igniter\User\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class CreateToken extends Controller
{
    public function __invoke(Request $request): Response
    {
        $request->validate([
            'email' => ['required', 'email:filter'],
            'password' => ['required', 'string', 'min:6', 'max:255'],
            'is_admin' => 'boolean',
            'device_name' => ['required', 'string', 'max:255'],
            'abilities.*' => 'regex:/^[a-zA-Z-_\*\.\:]+$/',
        ]);

        $forAdmin = $request->input('is_admin', false);

        $credentials = [
            'email' => $request->email,
            'password' => $request->password,
        ];

        /** @var CustomerGuard|UserGuard $auth */
        $auth = app($forAdmin ? 'admin.auth' : 'main.auth');
        /** @var null|Customer|User $user */
        $user = $auth->getByCredentials($credentials);

        if (!$user || !$auth->validateCredentials($user, $credentials)) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        if ($user instanceof Customer && !$user->hasVerifiedEmail()) {
            throw ValidationException::withMessages([
                'email' => [lang('igniter.user::default.login.alert_email_not_verified')],
            ]);
        }

        if ($user instanceof Customer && !$user->is_activated) {
            throw ValidationException::withMessages([
                'email' => [lang('igniter.user::default.login.alert_account_not_approved')],
            ]);
        }

        if (!$user->is_activated) {
            throw ValidationException::withMessages([
                'email' => ['Inactive user account'],
            ]);
        }

        // Lets extensions add sign-in checks the password alone does not cover,
        // such as two-factor authentication. Listeners refuse by throwing a
        // ValidationException.
        Event::dispatch('igniter.api.beforeCreateToken', [$user, $request]);

        $requestedAbilities = $request->input('abilities', ['*']);
        if ($user instanceof Customer && !in_array('*', $requestedAbilities, true)) {
            $deniedAbilities = array_values(array_filter(
                $requestedAbilities,
                fn(string $ability): bool => !Token::isCustomerAbility($ability),
            ));

            if ($deniedAbilities !== []) {
                throw ValidationException::withMessages([
                    'abilities' => [sprintf('The following abilities are not allowed for customers: %s',
                        implode(', ', $deniedAbilities),
                    )],
                ]);
            }
        }

        // Staff tokens only get the requested abilities their permissions allow.
        if ($user instanceof User) {
            $requestedAbilities = resolve(ApiManager::class)->limitTokenAbilities($user, array_values($requestedAbilities));
            if ($requestedAbilities === []) {
                throw ValidationException::withMessages([
                    'abilities' => [lang('igniter.api::default.alert_token_abilities_not_permitted')],
                ]);
            }
        }

        $token = Token::createToken($user, $request->device_name, $requestedAbilities);

        return response()->json([
            'status_code' => 201,
            'token' => $token->plainTextToken,
        ])->setStatusCode(201);
    }
}
