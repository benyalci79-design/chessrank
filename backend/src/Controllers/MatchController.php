<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Database;
use App\Http\ApiException;
use App\Http\Request;
use App\Http\Response;
use App\Middleware\AuthMiddleware;
use App\Repositories\MatchRepository;
use App\Repositories\UserRepository;
use App\Services\PgnValidator;
use App\Services\RankingService;
use PDOException;

final class MatchController
{
    private const TIME_CONTROLS = ['untimed', '10m', '3m'];
    private const INCREMENTS = [0, 2, 5, 10];
    private const RESULTS = ['win', 'loss', 'draw'];
    private const END_REASONS = ['checkmate', 'resign', 'stalemate', 'draw', 'timeout'];

    public function index(Request $request): never
    {
        $user = AuthMiddleware::authenticate($request);
        $limit = max(1, min(50, $request->queryInt('limit', 10)));
        $rows = (new MatchRepository())->recentForUser((int) $user['id'], $limit);

        Response::json([
            'matches' => array_map(self::serializeMatch(...), $rows),
        ]);
    }

    public function store(Request $request): never
    {
        $user = AuthMiddleware::authenticate($request);
        $data = $request->json();

        $botLevel = self::integerField($data, 'bot_level', 1, 10, 'INVALID_BOT_LEVEL');
        $playerColor = self::stringField($data, 'player_color', 'INVALID_COLOR');
        if (!in_array($playerColor, ['white', 'black'], true)) {
            throw new ApiException(422, 'INVALID_COLOR', 'Player color must be white or black.');
        }

        $timeControl = self::stringField($data, 'time_control', 'INVALID_TIME_CONTROL');
        if (!in_array($timeControl, self::TIME_CONTROLS, true)) {
            throw new ApiException(422, 'INVALID_TIME_CONTROL', 'Unsupported time control.');
        }

        $increment = self::integerField($data, 'increment_seconds', 0, 10, 'INVALID_INCREMENT');
        if (!in_array($increment, self::INCREMENTS, true)) {
            throw new ApiException(422, 'INVALID_INCREMENT', 'Increment must be 0, 2, 5 or 10 seconds.');
        }
        if ($timeControl === 'untimed' && $increment !== 0) {
            throw new ApiException(422, 'INVALID_INCREMENT', 'Untimed games cannot have an increment.');
        }

        $result = self::stringField($data, 'result', 'INVALID_RESULT');
        if (!in_array($result, self::RESULTS, true)) {
            throw new ApiException(422, 'INVALID_RESULT', 'Result must be win, loss or draw.');
        }

        $endReason = self::stringField($data, 'end_reason', 'INVALID_END_REASON');
        if (!in_array($endReason, self::END_REASONS, true)) {
            throw new ApiException(422, 'INVALID_END_REASON', 'Unsupported end reason.');
        }

        if ($result === 'draw') {
            if (!in_array($endReason, ['stalemate', 'draw'], true)) {
                throw new ApiException(422, 'INVALID_END_REASON', 'A draw must end by stalemate or a draw rule.');
            }
        } elseif (!in_array($endReason, ['checkmate', 'resign', 'timeout'], true)) {
            throw new ApiException(422, 'INVALID_END_REASON', 'A win or loss must end by mate, resignation or timeout.');
        }

        if ($endReason === 'timeout' && $timeControl === 'untimed') {
            throw new ApiException(422, 'INVALID_TIME_CONTROL', 'A timeout requires a timed game.');
        }

        $pgn = self::stringField($data, 'pgn', 'INVALID_PGN');
        $pgnResult = PgnValidator::validate($pgn, $playerColor, $result, $endReason, $timeControl);

        $db = Database::pdo();
        try {
            $db->beginTransaction();

            $users = new UserRepository();
            $locked = $users->findByIdForUpdate((int) $user['id']);
            if ($locked === null) {
                throw new ApiException(401, 'INVALID_TOKEN', 'The session token is invalid.');
            }

            $ranking = RankingService::applyOutcome(
                (int) $locked['rank_tier'],
                (int) $locked['points'],
                $result,
                $botLevel,
                $timeControl,
                $increment
            );

            $matches = new MatchRepository();
            $matchId = $matches->create([
                'user_id' => (int) $locked['id'],
                'bot_level' => $botLevel,
                'player_color' => $playerColor,
                'time_control' => $timeControl,
                'increment_seconds' => $increment,
                'result' => $result,
                'end_reason' => $endReason,
                'points_delta' => $ranking['points_delta'],
                'rank_before' => $ranking['rank_before'],
                'rank_after' => $ranking['rank_tier'],
                'pgn' => $pgn,
                'moves_count' => $pgnResult['moves_count'],
            ]);

            $users->updateProgress(
                (int) $locked['id'],
                $ranking['rank_tier'],
                $ranking['points']
            );

            $db->commit();

            $freshUser = $users->findById((int) $locked['id']);
            $match = $matches->findById($matchId);
            if ($freshUser === null || $match === null) {
                throw new \RuntimeException('Match was saved but could not be reloaded.');
            }

            Response::json([
                'match' => self::serializeMatch($match),
                'user' => RankingService::publicUser($freshUser),
                'points_delta' => $ranking['points_delta'],
                'rank_event' => $ranking['rank_event'],
                'rank_up_to' => $ranking['rank_up_to'],
                'ranks_gained' => $ranking['ranks_gained'],
            ], 201);
        } catch (ApiException $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        } catch (PDOException $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            error_log('Match persistence failed: ' . $e->getMessage());
            throw new ApiException(500, 'DATABASE_ERROR', 'The match could not be saved.');
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function serializeMatch(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'bot_level' => (int) $row['bot_level'],
            'player_color' => (string) $row['player_color'],
            'time_control' => (string) $row['time_control'],
            'increment_seconds' => (int) $row['increment_seconds'],
            'result' => (string) $row['result'],
            'end_reason' => (string) $row['end_reason'],
            'points_delta' => (int) $row['points_delta'],
            'rank_before' => (int) $row['rank_before'],
            'rank_after' => (int) $row['rank_after'],
            'moves_count' => (int) $row['moves_count'],
            'created_at' => RankingService::isoDate((string) $row['created_at']),
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function integerField(array $data, string $key, int $min, int $max, string $code): int
    {
        $raw = $data[$key] ?? null;
        if (is_int($raw)) {
            $value = $raw;
        } elseif (is_string($raw) && preg_match('/^-?\d+$/', $raw) === 1) {
            $value = (int) $raw;
        } else {
            throw new ApiException(422, $code, sprintf('%s must be an integer.', $key));
        }

        if ($value < $min || $value > $max) {
            throw new ApiException(422, $code, sprintf('%s is out of range.', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function stringField(array $data, string $key, string $code): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new ApiException(422, $code, sprintf('%s is required.', $key));
        }
        return trim($value);
    }
}
