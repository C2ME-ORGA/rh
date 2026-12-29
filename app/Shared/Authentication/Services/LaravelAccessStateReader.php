<?php

namespace App\Shared\Authentication\Services;

use App\Shared\Authentication\Contracts\AccessStateReader;
use App\Shared\Authentication\Data\AccessStateData;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Auth\UserProvider;
use InvalidArgumentException;
use LogicException;

final class LaravelAccessStateReader implements AccessStateReader
{
    public function __construct(
        private readonly AuthFactory $auth,
    ) {}

    public function forUserId(int $userId): ?AccessStateData
    {
        if ($userId < 1) {
            throw new InvalidArgumentException('L’identifiant utilisateur doit être un entier positif.');
        }

        $identity = $this->userProvider()->retrieveById($userId);

        if ($identity === null) {
            return null;
        }

        $password = $identity->getAuthPassword();

        return new AccessStateData(
            userId: $userId,
            credentialsAvailable: trim($password) !== '',
        );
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
