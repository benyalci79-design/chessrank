<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Http\ApiException;
use App\Http\Request;
use App\Http\Response;
use App\Middleware\AuthMiddleware;
use App\Repositories\UserRepository;
use App\Services\RankingService;

final class MeController
{
    public function show(Request $request): never
    {
        $authenticated = AuthMiddleware::authenticate($request);
        $user = (new UserRepository())->findById((int) $authenticated['id']);
        if ($user === null) {
            throw new ApiException(401, 'INVALID_TOKEN', 'The session token is invalid.');
        }

        Response::json(RankingService::mePayload($user));
    }
}
