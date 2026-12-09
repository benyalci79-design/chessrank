<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Http\ApiException;
use App\Http\Request;
use App\Repositories\TokenRepository;
use App\Repositories\UserRepository;

final class AuthMiddleware
{
    /**
     * @return array<string, mixed>
     */
    public static function authenticate(Request $request): array
    {
        $token = $request->bearerToken();
        if ($token === null) {
            throw new ApiException(401, 'AUTH_REQUIRED', 'A bearer token is required.');
        }

        $tokens = new TokenRepository();
        $stored = $tokens->findByHash(hash('sha256', $token));
        if ($stored === null) {
            throw new ApiException(401, 'INVALID_TOKEN', 'The session token is invalid.');
        }

        if (strtotime((string) $stored['expires_at'] . ' UTC') <= time()) {
            $tokens->delete((int) $stored['id']);
            throw new ApiException(401, 'TOKEN_EXPIRED', 'The session token has expired.');
        }

        $users = new UserRepository();
        $user = $users->findById((int) $stored['user_id']);
        if ($user === null) {
            throw new ApiException(401, 'INVALID_TOKEN', 'The session token is invalid.');
        }

        return $user;
    }
}
