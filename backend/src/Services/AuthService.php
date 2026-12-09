<?php

declare(strict_types=1);

namespace App\Services;

use App\Config;
use App\Http\ApiException;
use App\Repositories\TokenRepository;
use App\Repositories\UserRepository;
use PDOException;

final class AuthService
{
    private UserRepository $users;
    private TokenRepository $tokens;

    public function __construct()
    {
        $this->users = new UserRepository();
        $this->tokens = new TokenRepository();
    }

    /**
     * @return array{token: string, user: array<string, mixed>}
     */
    public function signup(string $username, string $email, string $password): array
    {
        $username = trim($username);
        $email = strtolower(trim($email));

        if (preg_match('/^[A-Za-z0-9_]{3,24}$/', $username) !== 1) {
            throw new ApiException(
                422,
                'INVALID_USERNAME',
                'Username must be 3-24 characters using letters, numbers or underscores.'
            );
        }

        if (strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new ApiException(422, 'INVALID_EMAIL', 'A valid email address is required.');
        }

        $passwordLength = strlen($password);
        if ($passwordLength < 8 || $passwordLength > 72) {
            throw new ApiException(422, 'INVALID_PASSWORD', 'Password must be between 8 and 72 characters.');
        }

        if ($this->users->findByEmail($email) !== null) {
            throw new ApiException(409, 'EMAIL_TAKEN', 'An account with this email already exists.');
        }
        if ($this->users->findByUsername($username) !== null) {
            throw new ApiException(409, 'USERNAME_TAKEN', 'This username is already taken.');
        }

        try {
            $userId = $this->users->create($username, $email, password_hash($password, PASSWORD_BCRYPT));
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                $message = $e->getMessage();
                if (str_contains($message, 'uq_users_email')) {
                    throw new ApiException(409, 'EMAIL_TAKEN', 'An account with this email already exists.');
                }
                throw new ApiException(409, 'USERNAME_TAKEN', 'This username is already taken.');
            }
            throw $e;
        }

        $user = $this->users->findById($userId);
        if ($user === null) {
            throw new \RuntimeException('Created user could not be loaded.');
        }

        return [
            'token' => $this->issueToken($userId),
            'user' => RankingService::publicUser($user),
        ];
    }

    /**
     * @return array{token: string, user: array<string, mixed>}
     */
    public function login(string $email, string $password): array
    {
        $email = strtolower(trim($email));
        if ($email === '' || $password === '') {
            throw new ApiException(401, 'INVALID_CREDENTIALS', 'Email and password are required.');
        }

        $user = $this->users->findByEmail($email);
        if ($user === null || !password_verify($password, (string) $user['password_hash'])) {
            throw new ApiException(401, 'INVALID_CREDENTIALS', 'Email or password is incorrect.');
        }

        $this->tokens->deleteExpiredForUser((int) $user['id']);

        return [
            'token' => $this->issueToken((int) $user['id']),
            'user' => RankingService::publicUser($user),
        ];
    }

    private function issueToken(int $userId): string
    {
        $token = bin2hex(random_bytes(32));
        $ttlDays = max(1, Config::int('TOKEN_TTL_DAYS', 7));
        $expiresAt = gmdate('Y-m-d H:i:s', time() + ($ttlDays * 86400));

        $this->tokens->create($userId, hash('sha256', $token), $expiresAt);

        return $token;
    }
}
