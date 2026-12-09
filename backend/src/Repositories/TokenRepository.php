<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database;
use PDO;

final class TokenRepository
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::pdo();
    }

    public function create(int $userId, string $tokenHash, string $expiresAt): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO api_tokens (user_id, token_hash, expires_at) VALUES (:user_id, :token_hash, :expires_at)'
        );
        $stmt->execute([
            'user_id' => $userId,
            'token_hash' => $tokenHash,
            'expires_at' => $expiresAt,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByHash(string $tokenHash): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM api_tokens WHERE token_hash = :token_hash LIMIT 1');
        $stmt->execute(['token_hash' => $tokenHash]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    public function delete(int $id): void
    {
        $stmt = $this->db->prepare('DELETE FROM api_tokens WHERE id = :id');
        $stmt->execute(['id' => $id]);
    }

    public function deleteExpiredForUser(int $userId): void
    {
        $stmt = $this->db->prepare(
            'DELETE FROM api_tokens WHERE user_id = :user_id AND expires_at <= UTC_TIMESTAMP()'
        );
        $stmt->execute(['user_id' => $userId]);
    }
}
