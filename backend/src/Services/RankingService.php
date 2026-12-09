<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;

final class RankingService
{
    /** @var list<int> Points required to complete each rank, from Rookie (1) to Grandmaster (10). */
    public const THRESHOLDS = [20, 45, 75, 110, 150, 195, 250, 320, 405, 500];

    /** @var list<string> Translation keys, shared with the Angular client through /api/me. */
    public const NAME_KEYS = [
        'ranks.rookie',
        'ranks.novice',
        'ranks.amateur',
        'ranks.player',
        'ranks.skilled',
        'ranks.expert',
        'ranks.candidate_master',
        'ranks.master',
        'ranks.international_master',
        'ranks.grandmaster',
    ];

    public const MAX_RANK = 10;

    public static function winPoints(int $botLevel, string $timeControl, int $incrementSeconds): int
    {
        $base = match ($timeControl) {
            'untimed' => 5,
            '10m' => 7,
            '3m' => 10,
            default => throw new \InvalidArgumentException('Unsupported time control.'),
        };

        $multiplier = 0.5 + (0.1 * $botLevel);
        $incrementBonus = $timeControl === 'untimed' ? 0 : intdiv($incrementSeconds, 5);

        return (int) round($base * $multiplier) + $incrementBonus;
    }

    public static function pointsForResult(
        string $result,
        int $botLevel,
        string $timeControl,
        int $incrementSeconds
    ): int {
        if ($result === 'loss') {
            return 0;
        }

        $win = self::winPoints($botLevel, $timeControl, $incrementSeconds);
        return $result === 'draw' ? intdiv($win, 2) : $win;
    }

    /**
     * Apply a match result to the player's current rank/points.
     *
     * @return array{rank_tier: int, points: int, points_delta: int, rank_before: int,
     *               rank_event: string|null, rank_up_to: int|null, ranks_gained: int}
     */
    public static function applyOutcome(
        int $rankTier,
        int $points,
        string $result,
        int $botLevel,
        string $timeControl,
        int $incrementSeconds
    ): array {
        $rankTier = max(1, min(self::MAX_RANK, $rankTier));
        $points = max(0, min(self::THRESHOLDS[9], $points));
        $delta = self::pointsForResult($result, $botLevel, $timeControl, $incrementSeconds);
        $before = $rankTier;
        $newTier = $rankTier;
        $newPoints = $points + $delta;

        while ($newTier < self::MAX_RANK && $newPoints >= self::THRESHOLDS[$newTier - 1]) {
            $newPoints -= self::THRESHOLDS[$newTier - 1];
            $newTier++;
        }

        if ($newTier === self::MAX_RANK) {
            $newPoints = min($newPoints, self::THRESHOLDS[self::MAX_RANK - 1]);
        }

        $rankEvent = $newTier > $before ? 'rank_up' : null;

        return [
            'rank_tier' => $newTier,
            'points' => $newPoints,
            'points_delta' => $delta,
            'rank_before' => $before,
            'rank_event' => $rankEvent,
            'rank_up_to' => $rankEvent === null ? null : $newTier,
            'ranks_gained' => $newTier - $before,
        ];
    }

    /**
     * @return array{tier: int, name_key: string, points: int, threshold: int, progress: float,
     *               progress_percent: float, next_tier: int|null, next_threshold: int|null,
     *               points_to_next: int, is_max_rank: bool, maxed: bool}
     */
    public static function presentation(int $rankTier, int $points): array
    {
        $tier = max(1, min(self::MAX_RANK, $rankTier));
        $threshold = self::THRESHOLDS[$tier - 1];
        $points = max(0, min($threshold, $points));
        $progress = $threshold > 0 ? round(($points / $threshold) * 100, 1) : 0.0;
        $isMaxRank = $tier === self::MAX_RANK;
        $maxed = $isMaxRank && $points >= $threshold;
        $nextTier = $isMaxRank ? null : $tier + 1;
        $nextThreshold = $isMaxRank ? null : self::THRESHOLDS[$tier];
        $pointsToNext = max(0, $threshold - $points);

        return [
            'tier' => $tier,
            'name_key' => self::NAME_KEYS[$tier - 1],
            'points' => $points,
            'threshold' => $threshold,
            'progress' => $progress,
            'progress_percent' => $progress,
            'next_tier' => $nextTier,
            'next_threshold' => $nextThreshold,
            'points_to_next' => $pointsToNext,
            'is_max_rank' => $isMaxRank,
            'maxed' => $maxed,
        ];
    }

    /**
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public static function publicUser(array $user): array
    {
        $tier = (int) ($user['rank_tier'] ?? 1);
        $points = (int) ($user['points'] ?? 0);
        $rank = self::presentation($tier, $points);

        return [
            'id' => (int) $user['id'],
            'username' => (string) $user['username'],
            'email' => (string) $user['email'],
            'rank_tier' => $rank['tier'],
            'points' => $rank['points'],
            'rank_name_key' => $rank['name_key'],
            'rank_threshold' => $rank['threshold'],
            'rank_progress' => $rank['progress'],
            'next_rank_threshold' => $rank['next_threshold'],
            'points_to_next' => $rank['points_to_next'],
            'rank_maxed' => $rank['maxed'],
            'is_max_rank' => $rank['is_max_rank'],
            'created_at' => self::isoDate((string) ($user['created_at'] ?? '')),
        ];
    }

    /**
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public static function mePayload(array $user): array
    {
        $tier = (int) $user['rank_tier'];
        $points = (int) $user['points'];

        return [
            'user' => self::publicUser($user),
            'rank' => self::presentation($tier, $points),
            'thresholds' => self::THRESHOLDS,
            'rank_names' => self::NAME_KEYS,
        ];
    }

    public static function isoDate(string $value): string
    {
        if ($value === '') {
            return '';
        }

        try {
            $date = new DateTimeImmutable($value, new DateTimeZone('UTC'));
            return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        } catch (\Exception) {
            return $value;
        }
    }
}
