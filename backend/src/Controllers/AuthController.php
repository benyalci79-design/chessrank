<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Http\ApiException;
use App\Http\Request;
use App\Http\Response;
use App\Services\AuthService;

final class AuthController
{
    public function signup(Request $request): never
    {
        $data = $request->json();
        $username = is_string($data['username'] ?? null) ? $data['username'] : '';
        $email = is_string($data['email'] ?? null) ? $data['email'] : '';
        $password = is_string($data['password'] ?? null) ? $data['password'] : '';

        if ($username === '' || $email === '' || $password === '') {
            throw new ApiException(422, 'VALIDATION_ERROR', 'Username, email and password are required.');
        }

        Response::json((new AuthService())->signup($username, $email, $password), 201);
    }

    public function login(Request $request): never
    {
        $data = $request->json();
        $email = is_string($data['email'] ?? null) ? $data['email'] : '';
        $password = is_string($data['password'] ?? null) ? $data['password'] : '';

        Response::json((new AuthService())->login($email, $password));
    }
}
