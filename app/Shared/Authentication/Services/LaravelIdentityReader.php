<?php

namespace App\Shared\Authentication\Services;

use App\Shared\Authentication\Contracts\IdentityReader;
use App\Shared\Authentication\Data\IdentityData;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Auth\UserProvider;
use InvalidArgumentException;
use LogicException;

final class LaravelIdentityReader implements IdentityReader
{
    public function __construct(
        private readonly AuthFactory $auth,
    ) {}

    public function forUserId(int $userId): ?IdentityData
    {
        if ($userId < 1) {
            throw new InvalidArgumentException('L’identifiant utilisateur doit être un entier positif.');
        }

        if ($this->userProvider()->retrieveById($userId) === null) {
            return null;
        }

        return new IdentityData(userId: $userId);
    }

    private function userProvider(): UserProvider
    {
        $guard = $this->auth->guard();

        if (! method_exists($guard, 'getProvider')) {
            throw new LogicException('Le guard d’authentification configuré ne fournit pas de fournisseur d’utilisateurs.');
        }

        return $guard->getProvider();
    }
}
