<?php

declare(strict_types=1);

namespace Igniter\Api\Console;

use Igniter\Api\Classes\ApiManager;
use Igniter\Api\Models\Token;
use Igniter\User\Models\Customer;
use Igniter\User\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Description('Issue API Access Tokens command.')]
#[Signature('igniter:api-token
    {--name= : The name to identify the token.}
    {--email= : The email of the user you want to issue a token.}
    {--admin : Specify to issue token for admin users}
    {--abilities=* : The abilities of the token.}')]
class IssueApiToken extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        $name = $this->option('name');
        $email = $this->option('email');
        $abilities = $this->option('abilities');
        $isForAdmin = (bool)$this->option('admin');

        $query = $isForAdmin ? User::query() : Customer::query();
        $query->where('email', $email);

        /** @var null|Customer|User $user */
        $user = $query->first();
        if (!$user) {
            $this->error($isForAdmin
                ? 'Admin user does not exist! Remove --admin option to issue token for customer.'
                : 'Customer does not exist! Maybe you forgot to add the --admin option?'
            );

            return;
        }

        $requestedAbilities = array_values((array)($abilities ?: ['*']));
        $abilities = $requestedAbilities;

        // Staff tokens only get the requested abilities their permissions allow.
        if ($user instanceof User) {
            $abilities = resolve(ApiManager::class)->limitTokenAbilities($user, $requestedAbilities);
            if ($abilities === []) {
                $this->error(lang('igniter.api::default.alert_token_abilities_not_permitted'));

                return;
            }
        }

        $accessToken = Token::createToken($user, $name, $abilities);
        $this->info(sprintf('Access Token: %s', $accessToken->plainTextToken));

        if ($abilities !== $requestedAbilities) {
            $this->line(sprintf('Abilities allowed by the staff permissions: %s', implode(', ', $abilities)));
        }
    }
}
