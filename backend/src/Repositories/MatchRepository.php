<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database;
use PDO;

final class MatchRepository
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::pdo();
    }

    /**
     * @param array<string, mixed> $match
     */
    public function create(array $match): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO matches
                (user_id, bot_level, player_color, time_control, increment_seconds, result, end_reason,
                 points_delta, rank_before, rank_after, pgn, moves_count)
             VALUES
                (:user_id, :bot_level, :player_color, :time_control, :increment_seconds, :result, :end_reason,
                 :points_delta, :rank_before, :rank_after, :pgn, :moves_count)'
        );
        $stmt->execute([
            'user_id' => $match['user_id'],
            'bot_level' => $match['bot_level'],
            'player_color' => $match['player_color'],
            'time_control' => $match['time_control'],
            'increment_seconds' => $match['increment_seconds'],
            'result' => $match['result'],
            'end_reason' => $match['end_reason'],
            'points_delta' => $match['points_delta'],
            'rank_before' => $match['rank_before'],
            'rank_after' => $match['rank_after'],
            'pgn' => $match['pgn'],
            'moves_count' => $match['moves_count'],
        ]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM matches WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recentForUser(int $userId, int $limit): array
    {
        $limit = max(1, min(50, $limit));
        $stmt = $this->db->prepare(
            'SELECT id, bot_level, player_color, time_control, increment_seconds, result, end_reason,
                    points_delta, rank_before, rank_after, moves_count, created_at
             FROM matches
             WHERE user_id = :user_id
             ORDER BY id DESC
             LIMIT ' . $limit
        );
        $stmt->execute(['user_id' => $userId]);
        return $stmt->fetchAll();
    }
}
