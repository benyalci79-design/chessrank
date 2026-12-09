<?php

declare(strict_types=1);

namespace App\Services;

use App\Chess\ChessException;
use App\Chess\ChessGame;
use App\Http\ApiException;

final class PgnValidator
{
    /**
     * Replays a PGN and verifies that it is legal and consistent with the
     * submitted result and termination reason.
     *
     * @return array{moves_count: int, final_fen: string}
     */
    public static function validate(
        string $pgn,
        string $playerColor,
        string $result,
        string $endReason,
        string $timeControl
    ): array {
        if ($pgn === '' || strlen($pgn) > 100000) {
            throw new ApiException(422, 'INVALID_PGN', 'PGN is empty or too large.');
        }

        $pgn = preg_replace('/^\xEF\xBB\xBF/', '', $pgn) ?? $pgn;
        $headers = self::parseHeaders($pgn);
        $movetext = preg_replace('/^\s*\[[^\r\n]*\]\s*$/m', ' ', $pgn) ?? $pgn;
        $movetext = preg_replace('/\{[^}]*\}/s', ' ', $movetext) ?? $movetext;
        $movetext = preg_replace('/;[^\r\n]*/', ' ', $movetext) ?? $movetext;
        $movetext = preg_replace('/^%.*$/m', ' ', $movetext) ?? $movetext;

        for ($i = 0; $i < 20; $i++) {
            $next = preg_replace('/\([^()]*\)/', ' ', $movetext);
            if ($next === null || $next === $movetext) {
                break;
            }
            $movetext = $next;
        }
        if (str_contains($movetext, '(') || str_contains($movetext, ')')) {
            throw new ApiException(422, 'INVALID_PGN', 'PGN contains an unbalanced variation.');
        }

        $movetext = preg_replace('/\$[0-9]+/', ' ', $movetext) ?? $movetext;
        $movetext = preg_replace('/\b\d+\.(?:\.\.)?/', ' ', $movetext) ?? $movetext;
        $tokens = preg_split('/\s+/', trim($movetext)) ?: [];
        $tokens = array_values(array_filter($tokens, static fn (string $token): bool => $token !== ''));

        $resultTokens = ['1-0', '0-1', '1/2-1/2', '*'];
        $movetextResult = null;
        $moveTokens = [];

        foreach ($tokens as $index => $token) {
            if (in_array($token, $resultTokens, true)) {
                if ($index !== count($tokens) - 1 || $movetextResult !== null) {
                    throw new ApiException(422, 'INVALID_PGN', 'The PGN result marker is misplaced.');
                }
                $movetextResult = $token;
                continue;
            }
            $moveTokens[] = $token;
        }

        if (count($moveTokens) > 1000) {
            throw new ApiException(422, 'INVALID_PGN', 'The PGN contains too many moves.');
        }

        $headerResult = $headers['result'] ?? null;
        if ($headerResult !== null && !in_array($headerResult, $resultTokens, true)) {
            throw new ApiException(422, 'INVALID_PGN', 'The PGN Result header is invalid.');
        }
        if ($movetextResult === '*') {
            $movetextResult = null;
        }
        if ($headerResult === '*') {
            $headerResult = null;
        }

        $expectedResult = match ($result) {
            'win' => $playerColor === 'white' ? '1-0' : '0-1',
            'loss' => $playerColor === 'white' ? '0-1' : '1-0',
            'draw' => '1/2-1/2',
            default => throw new ApiException(422, 'INVALID_RESULT', 'Invalid result value.'),
        };

        if ($headerResult === null && $movetextResult === null) {
            throw new ApiException(422, 'INVALID_PGN', 'The PGN must declare a game result.');
        }

        if ($headerResult !== null && $headerResult !== $expectedResult) {
            throw new ApiException(422, 'RESULT_MISMATCH', 'The PGN result does not match the submitted result.');
        }
        if ($movetextResult !== null && $movetextResult !== $expectedResult) {
            throw new ApiException(422, 'RESULT_MISMATCH', 'The PGN result does not match the submitted result.');
        }
        if ($headerResult !== null && $movetextResult !== null && $headerResult !== $movetextResult) {
            throw new ApiException(422, 'RESULT_MISMATCH', 'The PGN contains conflicting result markers.');
        }

        if (isset($headers['fen']) || ($headers['setup'] ?? '') === '1') {
            throw new ApiException(422, 'INVALID_PGN', 'Custom starting positions are not supported.');
        }

        $game = ChessGame::start();
        foreach ($moveTokens as $index => $san) {
            try {
                $move = $game->playSan($san);
            } catch (ChessException) {
                throw new ApiException(422, 'INVALID_PGN', sprintf('Illegal position at ply %d.', $index + 1));
            }
            if ($move === null) {
                throw new ApiException(
                    422,
                    'INVALID_PGN',
                    sprintf('Illegal move "%s" at ply %d.', $san, $index + 1)
                );
            }
        }

        self::verifyTermination($game, $result, $playerColor, $endReason, $timeControl);

        return [
            'moves_count' => count($moveTokens),
            'final_fen' => $game->fen(),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function parseHeaders(string $pgn): array
    {
        $headers = [];
        if (preg_match_all('/^\s*\[([A-Za-z0-9_]+)\s+"([^"]*)"\]\s*$/m', $pgn, $matches, PREG_SET_ORDER) === false) {
            return $headers;
        }

        foreach ($matches as $match) {
            $headers[strtolower($match[1])] = $match[2];
        }

        return $headers;
    }

    private static function verifyTermination(
        ChessGame $game,
        string $result,
        string $playerColor,
        string $endReason,
        string $timeControl
    ): void {
        if ($endReason === 'checkmate') {
            if (!$game->isCheckmate()) {
                throw new ApiException(422, 'RESULT_MISMATCH', 'The PGN does not end in checkmate.');
            }
            $winner = $game->turn() === 'w' ? 'black' : 'white';
            $playerWon = $winner === $playerColor;
            if (($result === 'win') !== $playerWon || $result === 'draw') {
                throw new ApiException(422, 'RESULT_MISMATCH', 'The checkmate winner does not match the result.');
            }
            return;
        }

        if ($endReason === 'stalemate') {
            if (!$game->isStalemate() || $result !== 'draw') {
                throw new ApiException(422, 'RESULT_MISMATCH', 'The PGN does not end in stalemate.');
            }
            return;
        }

        if ($endReason === 'draw') {
            $drawByRules = $game->isFiftyMoveDraw()
                || $game->isThreefoldRepetition()
                || $game->isInsufficientMaterial();
            if ($result !== 'draw' || !$drawByRules || $game->isCheckmate()) {
                throw new ApiException(422, 'RESULT_MISMATCH', 'The PGN does not satisfy a draw rule.');
            }
            return;
        }

        if ($endReason === 'timer' || $endReason === 'timeout') {
            if ($timeControl === 'untimed') {
                throw new ApiException(422, 'INVALID_END_REASON', 'Timeouts are only valid in timed games.');
            }
        }

        if ($game->isCheckmate() || $game->isStalemate()) {
            throw new ApiException(
                422,
                'RESULT_MISMATCH',
                'The game ended by resignation or timeout but the PGN already ended the game.'
            );
        }
    }
}
