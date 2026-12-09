<?php

declare(strict_types=1);

namespace App\Chess;

/**
 * A compact, dependency-free chess position implementation used to replay and
 * validate PGN on the server. It supports all standard rules, including
 * castling, en passant, promotion, checkmate, stalemate, the fifty-move rule,
 * threefold repetition and insufficient material.
 */
final class ChessGame
{
    public const START_FEN = 'rnbqkbnr/pppppppp/8/8/8/8/PPPPPPPP/RNBQKBNR w KQkq - 0 1';

    /** @var array<int, string> 64 squares, index 0 = a8, index 63 = h1 */
    private array $board = [];
    private string $turn = 'w';
    private string $castling = 'KQkq';
    private ?string $ep = null;
    private int $halfmove = 0;
    private int $fullmove = 1;

    /** @var array<string, int> */
    private array $positionCounts = [];

    private function __construct()
    {
    }

    public static function fromFen(string $fen): self
    {
        $game = new self();
        $game->loadFen($fen);
        return $game;
    }

    public static function start(): self
    {
        return self::fromFen(self::START_FEN);
    }

    private function loadFen(string $fen): void
    {
        $parts = preg_split('/\s+/', trim($fen));
        if ($parts === false || count($parts) < 4) {
            throw new ChessException('Invalid FEN.');
        }

        $rows = explode('/', $parts[0]);
        if (count($rows) !== 8) {
            throw new ChessException('Invalid FEN board.');
        }

        $this->board = array_fill(0, 64, '.');
        foreach ($rows as $r => $row) {
            $c = 0;
            foreach (str_split($row) as $char) {
                if (ctype_digit($char)) {
                    $c += (int) $char;
                    continue;
                }
                if (!str_contains('prnbqkPRNBQK', $char) || $c > 7) {
                    throw new ChessException('Invalid FEN piece placement.');
                }
                $this->board[($r * 8) + $c] = $char;
                $c++;
            }
            if ($c !== 8) {
                throw new ChessException('Invalid FEN rank.');
            }
        }

        $this->turn = $parts[1] === 'b' ? 'b' : 'w';
        $this->castling = $parts[2] === '-' ? '' : $parts[2];
        $this->ep = ($parts[3] === '-' || $parts[3] === '') ? null : strtolower($parts[3]);
        $this->halfmove = isset($parts[4]) ? max(0, (int) $parts[4]) : 0;
        $this->fullmove = isset($parts[5]) ? max(1, (int) $parts[5]) : 1;
        $this->positionCounts = [$this->positionKey() => 1];
    }

    public function fen(): string
    {
        return implode(' ', [
            $this->placement(),
            $this->turn,
            $this->castling === '' ? '-' : $this->castling,
            $this->ep ?? '-',
            (string) $this->halfmove,
            (string) $this->fullmove,
        ]);
    }

    public function placement(): string
    {
        $rows = [];
        for ($r = 0; $r < 8; $r++) {
            $row = '';
            $empty = 0;
            for ($c = 0; $c < 8; $c++) {
                $piece = $this->board[($r * 8) + $c];
                if ($piece === '.') {
                    $empty++;
                    continue;
                }
                if ($empty > 0) {
                    $row .= (string) $empty;
                    $empty = 0;
                }
                $row .= $piece;
            }
            if ($empty > 0) {
                $row .= (string) $empty;
            }
            $rows[] = $row;
        }
        return implode('/', $rows);
    }

    public function turn(): string
    {
        return $this->turn;
    }

    public function halfmoveClock(): int
    {
        return $this->halfmove;
    }

    public function positionKey(): string
    {
        return implode(' ', [
            $this->placement(),
            $this->turn,
            $this->castling === '' ? '-' : $this->castling,
            $this->ep ?? '-',
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function legalMoves(): array
    {
        $legal = [];
        foreach ($this->pseudoMoves() as $move) {
            $probe = clone $this;
            $probe->applyMove($move);
            if (!$probe->inCheck($this->turn)) {
                $legal[] = $move;
            }
        }
        return $legal;
    }

    public function inCheck(?string $color = null): bool
    {
        $color ??= $this->turn;
        $king = $this->findKing($color);
        if ($king === null) {
            return false;
        }
        return $this->isAttacked($king[0], $king[1], $color === 'w' ? 'b' : 'w');
    }

    public function isCheckmate(): bool
    {
        return $this->inCheck($this->turn) && $this->legalMoves() === [];
    }

    public function isStalemate(): bool
    {
        return !$this->inCheck($this->turn) && $this->legalMoves() === [];
    }

    public function isFiftyMoveDraw(): bool
    {
        return $this->halfmove >= 100;
    }

    public function isThreefoldRepetition(): bool
    {
        foreach ($this->positionCounts as $count) {
            if ($count >= 3) {
                return true;
            }
        }
        return false;
    }

    public function isInsufficientMaterial(): bool
    {
        $knights = 0;
        $bishops = [];
        $minorTotal = 0;

        foreach ($this->board as $index => $piece) {
            $type = strtolower($piece);
            if ($piece === '.') {
                continue;
            }
            if (in_array($type, ['p', 'r', 'q'], true)) {
                return false;
            }
            if ($type === 'n') {
                $knights++;
                $minorTotal++;
            } elseif ($type === 'b') {
                $bishops[] = ((intdiv($index, 8) + ($index % 8)) % 2);
                $minorTotal++;
            }
        }

        if ($minorTotal === 0 || $minorTotal === 1) {
            return true;
        }

        if ($knights === 0 && count($bishops) === $minorTotal && count($bishops) > 0) {
            return count(array_unique($bishops)) === 1;
        }

        return false;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function playSan(string $san): ?array
    {
        $wanted = $this->normalizeSan($san);
        $wantedWithoutCheck = rtrim($wanted, '+#');

        foreach ($this->legalMoves() as $move) {
            $canonical = $this->moveToSan($move);
            if ($canonical === $wanted || rtrim($canonical, '+#') === $wantedWithoutCheck) {
                $this->applyMove($move);
                return $move;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $move
     */
    public function moveToSan(array $move): string
    {
        $from = $move['from'];
        $to = $move['to'];
        $piece = strtoupper($this->board[($from[0] * 8) + $from[1]]);
        $isCastle = $move['castle'] !== null;
        $isCapture = $move['capture'];

        if ($isCastle) {
            $san = $move['castle'] === 'K' ? 'O-O' : 'O-O-O';
        } elseif ($piece === 'P') {
            $san = '';
            if ($isCapture) {
                $san .= self::fileChar($from[1]) . 'x';
            }
            $san .= self::squareName($to[0], $to[1]);
            if ($move['promotion'] !== null) {
                $san .= '=' . $move['promotion'];
            }
        } else {
            $san = $piece;
            $others = [];
            foreach ($this->legalMoves() as $candidate) {
                if ($candidate === $move || $candidate['from'] === $from) {
                    continue;
                }
                if ($candidate['promotion'] !== null) {
                    continue;
                }
                if ($candidate['to'] !== $to) {
                    continue;
                }
                $otherPiece = strtoupper($this->board[($candidate['from'][0] * 8) + $candidate['from'][1]]);
                if ($otherPiece === $piece) {
                    $others[] = $candidate;
                }
            }

            if ($others !== []) {
                $sameFile = false;
                $sameRank = false;
                foreach ($others as $other) {
                    if ($other['from'][1] === $from[1]) {
                        $sameFile = true;
                    }
                    if ($other['from'][0] === $from[0]) {
                        $sameRank = true;
                    }
                }
                if (!$sameFile) {
                    $san .= self::fileChar($from[1]);
                } elseif (!$sameRank) {
                    $san .= (string) (8 - $from[0]);
                } else {
                    $san .= self::fileChar($from[1]) . (string) (8 - $from[0]);
                }
            }

            if ($isCapture) {
                $san .= 'x';
            }
            $san .= self::squareName($to[0], $to[1]);
        }

        $probe = clone $this;
        $probe->applyMove($move);
        if ($probe->inCheck($probe->turn)) {
            $san .= $probe->legalMoves() === [] ? '#' : '+';
        }

        return $san;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function pseudoMoves(): array
    {
        $moves = [];
        for ($r = 0; $r < 8; $r++) {
            for ($c = 0; $c < 8; $c++) {
                $piece = $this->board[($r * 8) + $c];
                if ($piece === '.') {
                    continue;
                }
                $color = ctype_upper($piece) ? 'w' : 'b';
                if ($color !== $this->turn) {
                    continue;
                }

                $type = strtolower($piece);
                if ($type === 'p') {
                    $this->pawnMoves($r, $c, $color, $moves);
                } elseif ($type === 'n') {
                    $this->offsetMoves($r, $c, $color, self::knightOffsets(), $moves);
                } elseif ($type === 'b') {
                    $this->slidingMoves($r, $c, $color, self::bishopOffsets(), $moves);
                } elseif ($type === 'r') {
                    $this->slidingMoves($r, $c, $color, self::rookOffsets(), $moves);
                } elseif ($type === 'q') {
                    $this->slidingMoves($r, $c, $color, self::queenOffsets(), $moves);
                } else {
                    $this->kingMoves($r, $c, $color, $moves);
                }
            }
        }
        return $moves;
    }

    /**
     * @param list<array<string, mixed>> $moves
     */
    private function pawnMoves(int $r, int $c, string $color, array &$moves): void
    {
        $direction = $color === 'w' ? -1 : 1;
        $startRow = $color === 'w' ? 6 : 1;
        $promotionRow = $color === 'w' ? 0 : 7;

        $oneR = $r + $direction;
        if ($this->inside($oneR, $c) && $this->board[($oneR * 8) + $c] === '.') {
            $this->addPawnMove($r, $c, $oneR, $c, $color, false, false, $promotionRow, $moves);
            $twoR = $r + (2 * $direction);
            if ($r === $startRow && $this->board[($twoR * 8) + $c] === '.') {
                $moves[] = $this->move($r, $c, $twoR, $c, $color, 'P', null, false, false, null, true);
            }
        }

        foreach ([-1, 1] as $dc) {
            $nr = $r + $direction;
            $nc = $c + $dc;
            if (!$this->inside($nr, $nc)) {
                continue;
            }
            $target = $this->board[($nr * 8) + $nc];
            $enemy = $color === 'w' ? ctype_lower($target) : ctype_upper($target);
            $enPassant = $target === '.' && $this->ep === self::squareName($nr, $nc);
            if (($target !== '.' && $enemy) || $enPassant) {
                $this->addPawnMove($r, $c, $nr, $nc, $color, true, $enPassant, $promotionRow, $moves);
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $moves
     */
    private function addPawnMove(
        int $fromR,
        int $fromC,
        int $toR,
        int $toC,
        string $color,
        bool $capture,
        bool $enPassant,
        int $promotionRow,
        array &$moves
    ): void {
        if ($toR === $promotionRow) {
            foreach (['Q', 'R', 'B', 'N'] as $promotion) {
                $moves[] = $this->move(
                    $fromR,
                    $fromC,
                    $toR,
                    $toC,
                    $color,
                    'P',
                    $promotion,
                    $capture,
                    $enPassant,
                    null,
                    false
                );
            }
            return;
        }

        $moves[] = $this->move(
            $fromR,
            $fromC,
            $toR,
            $toC,
            $color,
            'P',
            null,
            $capture,
            $enPassant,
            null,
            false
        );
    }

    /**
     * @param list<array{int, int}> $offsets
     * @param list<array<string, mixed>> $moves
     */
    private function offsetMoves(int $r, int $c, string $color, array $offsets, array &$moves): void
    {
        $piece = $this->board[($r * 8) + $c];
        foreach ($offsets as [$dr, $dc]) {
            $nr = $r + $dr;
            $nc = $c + $dc;
            if (!$this->inside($nr, $nc)) {
                continue;
            }
            $target = $this->board[($nr * 8) + $nc];
            if ($target !== '.' && $this->colorOf($target) === $color) {
                continue;
            }
            $moves[] = $this->move(
                $r,
                $c,
                $nr,
                $nc,
                $color,
                $piece,
                null,
                $target !== '.',
                false,
                null,
                false
            );
        }
    }

    /**
     * @param list<array{int, int}> $offsets
     * @param list<array<string, mixed>> $moves
     */
    private function slidingMoves(int $r, int $c, string $color, array $offsets, array &$moves): void
    {
        $piece = $this->board[($r * 8) + $c];
        foreach ($offsets as [$dr, $dc]) {
            $nr = $r + $dr;
            $nc = $c + $dc;
            while ($this->inside($nr, $nc)) {
                $target = $this->board[($nr * 8) + $nc];
                if ($target === '.') {
                    $moves[] = $this->move($r, $c, $nr, $nc, $color, $piece, null, false, false, null, false);
                } else {
                    if ($this->colorOf($target) !== $color) {
                        $moves[] = $this->move($r, $c, $nr, $nc, $color, $piece, null, true, false, null, false);
                    }
                    break;
                }
                $nr += $dr;
                $nc += $dc;
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $moves
     */
    private function kingMoves(int $r, int $c, string $color, array &$moves): void
    {
        $this->offsetMoves($r, $c, $color, self::kingOffsets(), $moves);

        $homeRow = $color === 'w' ? 7 : 0;
        if ($r !== $homeRow || $c !== 4 || $this->inCheck($color)) {
            return;
        }

        $opponent = $color === 'w' ? 'b' : 'w';
        $rook = $color === 'w' ? 'R' : 'r';
        $king = $color === 'w' ? 'K' : 'k';

        if (
            str_contains($this->castling, $color === 'w' ? 'K' : 'k')
            && $this->board[($homeRow * 8) + 7] === $rook
            && $this->board[($homeRow * 8) + 5] === '.'
            && $this->board[($homeRow * 8) + 6] === '.'
            && !$this->isAttacked($homeRow, 5, $opponent)
            && !$this->isAttacked($homeRow, 6, $opponent)
            && $this->board[($homeRow * 8) + 4] === $king
        ) {
            $moves[] = $this->move($r, $c, $homeRow, 6, $color, $king, null, false, false, 'K', false);
        }

        if (
            str_contains($this->castling, $color === 'w' ? 'Q' : 'q')
            && $this->board[($homeRow * 8) + 0] === $rook
            && $this->board[($homeRow * 8) + 1] === '.'
            && $this->board[($homeRow * 8) + 2] === '.'
            && $this->board[($homeRow * 8) + 3] === '.'
            && !$this->isAttacked($homeRow, 3, $opponent)
            && !$this->isAttacked($homeRow, 2, $opponent)
            && $this->board[($homeRow * 8) + 4] === $king
        ) {
            $moves[] = $this->move($r, $c, $homeRow, 2, $color, $king, null, false, false, 'Q', false);
        }
    }

    /**
     * @param array<string, mixed> $move
     */
    private function applyMove(array $move): void
    {
        $fromR = $move['from'][0];
        $fromC = $move['from'][1];
        $toR = $move['to'][0];
        $toC = $move['to'][1];
        $piece = $this->board[($fromR * 8) + $fromC];
        $color = $this->colorOf($piece);
        $type = strtolower($piece);
        $captured = $this->board[($toR * 8) + $toC];

        if ($move['enpassant']) {
            $captureRow = $color === 'w' ? $toR + 1 : $toR - 1;
            $this->board[($captureRow * 8) + $toC] = '.';
            $captured = $color === 'w' ? 'p' : 'P';
        }

        $this->board[($fromR * 8) + $fromC] = '.';

        if ($move['promotion'] !== null) {
            $promoted = $color === 'w' ? strtoupper($move['promotion']) : strtolower($move['promotion']);
            $this->board[($toR * 8) + $toC] = $promoted;
        } else {
            $this->board[($toR * 8) + $toC] = $piece;
        }

        if ($move['castle'] !== null) {
            $homeRow = $color === 'w' ? 7 : 0;
            if ($move['castle'] === 'K') {
                $rook = $this->board[($homeRow * 8) + 7];
                $this->board[($homeRow * 8) + 7] = '.';
                $this->board[($homeRow * 8) + 5] = $rook;
            } else {
                $rook = $this->board[($homeRow * 8) + 0];
                $this->board[($homeRow * 8) + 0] = '.';
                $this->board[($homeRow * 8) + 3] = $rook;
            }
        }

        if ($type === 'k') {
            $this->removeCastling($color === 'w' ? 'KQ' : 'kq');
        }
        if ($fromR === 7 && $fromC === 0) {
            $this->removeCastling('Q');
        }
        if ($fromR === 7 && $fromC === 7) {
            $this->removeCastling('K');
        }
        if ($fromR === 0 && $fromC === 0) {
            $this->removeCastling('q');
        }
        if ($fromR === 0 && $fromC === 7) {
            $this->removeCastling('k');
        }
        if ($toR === 7 && $toC === 0) {
            $this->removeCastling('Q');
        }
        if ($toR === 7 && $toC === 7) {
            $this->removeCastling('K');
        }
        if ($toR === 0 && $toC === 0) {
            $this->removeCastling('q');
        }
        if ($toR === 0 && $toC === 7) {
            $this->removeCastling('k');
        }

        $this->ep = null;
        if ($move['double']) {
            $epRow = intdiv($fromR + $toR, 2);
            $this->ep = self::squareName($epRow, $fromC);
        }

        if ($type === 'p' || $captured !== '.') {
            $this->halfmove = 0;
        } else {
            $this->halfmove++;
        }

        if ($this->turn === 'b') {
            $this->fullmove++;
        }
        $this->turn = $this->turn === 'w' ? 'b' : 'w';

        $key = $this->positionKey();
        $this->positionCounts[$key] = ($this->positionCounts[$key] ?? 0) + 1;
    }

    private function isAttacked(int $r, int $c, string $byColor): bool
    {
        $pawn = $byColor === 'w' ? 'P' : 'p';
        $sourceRow = $byColor === 'w' ? $r + 1 : $r - 1;
        foreach ([-1, 1] as $dc) {
            $pc = $c + $dc;
            if ($this->inside($sourceRow, $pc) && $this->board[($sourceRow * 8) + $pc] === $pawn) {
                return true;
            }
        }

        $knight = $byColor === 'w' ? 'N' : 'n';
        foreach (self::knightOffsets() as [$dr, $dc]) {
            $nr = $r + $dr;
            $nc = $c + $dc;
            if ($this->inside($nr, $nc) && $this->board[($nr * 8) + $nc] === $knight) {
                return true;
            }
        }

        $king = $byColor === 'w' ? 'K' : 'k';
        foreach (self::kingOffsets() as [$dr, $dc]) {
            $nr = $r + $dr;
            $nc = $c + $dc;
            if ($this->inside($nr, $nc) && $this->board[($nr * 8) + $nc] === $king) {
                return true;
            }
        }

        $rook = $byColor === 'w' ? 'R' : 'r';
        $queen = $byColor === 'w' ? 'Q' : 'q';
        $bishop = $byColor === 'w' ? 'B' : 'b';

        foreach (self::rookOffsets() as [$dr, $dc]) {
            $nr = $r + $dr;
            $nc = $c + $dc;
            while ($this->inside($nr, $nc)) {
                $piece = $this->board[($nr * 8) + $nc];
                if ($piece !== '.') {
                    if ($piece === $rook || $piece === $queen) {
                        return true;
                    }
                    break;
                }
                $nr += $dr;
                $nc += $dc;
            }
        }

        foreach (self::bishopOffsets() as [$dr, $dc]) {
            $nr = $r + $dr;
            $nc = $c + $dc;
            while ($this->inside($nr, $nc)) {
                $piece = $this->board[($nr * 8) + $nc];
                if ($piece !== '.') {
                    if ($piece === $bishop || $piece === $queen) {
                        return true;
                    }
                    break;
                }
                $nr += $dr;
                $nc += $dc;
            }
        }

        return false;
    }

    /**
     * @return array{int, int}|null
     */
    private function findKing(string $color): ?array
    {
        $king = $color === 'w' ? 'K' : 'k';
        foreach ($this->board as $index => $piece) {
            if ($piece === $king) {
                return [intdiv($index, 8), $index % 8];
            }
        }
        return null;
    }

    private function removeCastling(string $rights): void
    {
        foreach (str_split($rights) as $right) {
            $this->castling = str_replace($right, '', $this->castling);
        }
    }

    private function normalizeSan(string $san): string
    {
        $san = str_replace(['0-0-0', '0-0'], ['O-O-O', 'O-O'], trim($san));
        $san = preg_replace('/\s+/', '', $san) ?? $san;
        $san = preg_replace('/e\.p\./i', '', $san) ?? $san;
        $san = preg_replace('/([a-h][18])([QRBN])(?=$|[+#])/', '$1=$2', $san) ?? $san;
        $san = preg_replace('/[!?]+$/', '', $san) ?? $san;
        return $san;
    }

    /**
     * @param list<array<string, mixed>> $moves
     * @return array<string, mixed>
     */
    private function move(
        int $fromR,
        int $fromC,
        int $toR,
        int $toC,
        string $color,
        string $piece,
        ?string $promotion,
        bool $capture,
        bool $enPassant,
        ?string $castle,
        bool $double
    ): array {
        return [
            'from' => [$fromR, $fromC],
            'to' => [$toR, $toC],
            'color' => $color,
            'piece' => strtoupper($piece),
            'promotion' => $promotion,
            'capture' => $capture,
            'enpassant' => $enPassant,
            'castle' => $castle,
            'double' => $double,
        ];
    }

    private function colorOf(string $piece): string
    {
        return ctype_upper($piece) ? 'w' : 'b';
    }

    private function inside(int $r, int $c): bool
    {
        return $r >= 0 && $r < 8 && $c >= 0 && $c < 8;
    }

    private static function fileChar(int $c): string
    {
        return chr(ord('a') + $c);
    }

    private static function squareName(int $r, int $c): string
    {
        return self::fileChar($c) . (string) (8 - $r);
    }

    /**
     * @return list<array{int, int}>
     */
    private static function knightOffsets(): array
    {
        return [[-2, -1], [-2, 1], [-1, -2], [-1, 2], [1, -2], [1, 2], [2, -1], [2, 1]];
    }

    /**
     * @return list<array{int, int}>
     */
    private static function bishopOffsets(): array
    {
        return [[-1, -1], [-1, 1], [1, -1], [1, 1]];
    }

    /**
     * @return list<array{int, int}>
     */
    private static function rookOffsets(): array
    {
        return [[-1, 0], [1, 0], [0, -1], [0, 1]];
    }

    /**
     * @return list<array{int, int}>
     */
    private static function queenOffsets(): array
    {
        return array_merge(self::rookOffsets(), self::bishopOffsets());
    }

    /**
     * @return list<array{int, int}>
     */
    private static function kingOffsets(): array
    {
        return [[-1, -1], [-1, 0], [-1, 1], [0, -1], [0, 1], [1, -1], [1, 0], [1, 1]];
    }
}
