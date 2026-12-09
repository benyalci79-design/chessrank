<?php

declare(strict_types=1);

use App\Chess\ChessGame;
use App\Services\PgnValidator;
use App\Services\RankingService;

$src = dirname(__DIR__) . '/src';
spl_autoload_register(static function (string $class) use ($src): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = $src . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

function check(bool $condition, string $label): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    echo "ok - {$label}\n";
}

$baseHeaders = "[Event \"ChessRank test\"]\n[Site \"localhost\"]\n[Date \"2026.12.09\"]\n[Round \"1\"]\n";

// Fool's mate: black delivers checkmate.
$pgn = $baseHeaders . "[White \"Player\"]\n[Black \"Stockfish\"]\n[Result \"0-1\"]\n\n1. f3 e5 2. g4 Qh4# 0-1\n";
$result = PgnValidator::validate($pgn, 'black', 'win', 'checkmate', '10m');
check($result['moves_count'] === 4, 'fools mate PGN has four plies');

// White mates in three.
$pgn = $baseHeaders . "[White \"Player\"]\n[Black \"Stockfish\"]\n[Result \"1-0\"]\n\n1. e4 f6 2. d4 g5 3. Qh5# 1-0\n";
PgnValidator::validate($pgn, 'white', 'win', 'checkmate', '3m');
check(true, 'white checkmate PGN validates');

// Threefold repetition draw.
$pgn = $baseHeaders . "[White \"Player\"]\n[Black \"Stockfish\"]\n[Result \"1/2-1/2\"]\n\n1. Nf3 Nf6 2. Ng1 Ng8 3. Nf3 Nf6 4. Ng1 Ng8 1/2-1/2\n";
PgnValidator::validate($pgn, 'white', 'draw', 'draw', 'untimed');
check(true, 'threefold repetition draw validates');

// Resignation before a terminal position.
$pgn = $baseHeaders . "[White \"Player\"]\n[Black \"Stockfish\"]\n[Result \"0-1\"]\n\n1. e4 e5 2. Nf3 Nc6 0-1\n";
PgnValidator::validate($pgn, 'white', 'loss', 'resign', '10m');
check(true, 'resignation PGN validates');

// Timeout midgame.
$pgn = $baseHeaders . "[White \"Stockfish\"]\n[Black \"Player\"]\n[Result \"0-1\"]\n\n1. e4 e5 2. Nf3 Nc6 0-1\n";
PgnValidator::validate($pgn, 'black', 'win', 'timeout', '3m');
check(true, 'timeout PGN validates');

// Illegal SAN must be rejected.
$pgn = $baseHeaders . "[Result \"1-0\"]\n\n1. e5 e4 1-0\n";
try {
    PgnValidator::validate($pgn, 'white', 'win', 'resign', 'untimed');
    check(false, 'illegal SAN is rejected');
} catch (App\Http\ApiException $e) {
    check($e->errorCode === 'INVALID_PGN', 'illegal SAN is rejected');
}

// Result mismatch must be rejected.
$pgn = $baseHeaders . "[Result \"1-0\"]\n\n1. f3 e5 2. g4 Qh4# 1-0\n";
try {
    PgnValidator::validate($pgn, 'white', 'win', 'checkmate', '10m');
    check(false, 'checkmate winner mismatch is rejected');
} catch (App\Http\ApiException $e) {
    check($e->errorCode === 'RESULT_MISMATCH', 'checkmate winner mismatch is rejected');
}

$game = ChessGame::start();
check($game->playSan('e4') !== null, 'ChessGame accepts e4');
check($game->playSan('e5') !== null, 'ChessGame accepts e5');
check($game->playSan('Nf3') !== null, 'ChessGame accepts Nf3');
check($game->isThreefoldRepetition() === false, 'threefold is false in a fresh sequence');

// En passant.
$game = ChessGame::start();
foreach (['e4', 'a6', 'e5', 'd5'] as $san) {
    check($game->playSan($san) !== null, "ChessGame accepts {$san}");
}
check($game->playSan('exd6') !== null, 'ChessGame accepts en passant capture');
check(str_contains($game->fen(), 'p2P4'), 'en passant removes the captured pawn');

// Castling.
$game = ChessGame::fromFen('r3k2r/8/8/8/8/8/8/R3K2R w KQkq - 0 1');
check($game->playSan('O-O') !== null, 'ChessGame accepts kingside castling');
check($game->playSan('O-O-O') !== null, 'ChessGame accepts queenside castling');

// Promotion.
$game = ChessGame::fromFen('7k/P7/8/8/8/8/8/7K w - - 0 1');
$promotion = $game->playSan('a8=Q+');
check($promotion !== null, 'ChessGame accepts a queen promotion');
check(str_contains($game->fen(), 'Q6k'), 'promotion places a queen on the last rank');

// Terminal rules.
$stalemate = ChessGame::fromFen('7k/5Q2/6K1/8/8/8/8/8 b - - 0 1');
check($stalemate->isStalemate(), 'stalemate detection works');
check($stalemate->isCheckmate() === false, 'stalemate is not checkmate');

$fifty = ChessGame::fromFen('7k/8/8/8/8/8/8/K7 w - - 100 80');
check($fifty->isFiftyMoveDraw(), 'fifty-move rule detection works');

$insufficient = ChessGame::fromFen('7k/8/8/8/8/8/8/KB6 w - - 0 1');
check($insufficient->isInsufficientMaterial(), 'insufficient material detection works');

check(RankingService::winPoints(1, 'untimed', 0) === 3, 'untimed level 1 win is 3 points');
check(RankingService::winPoints(10, '10m', 10) === 13, '10m level 10 +10s win is 13 points');
check(RankingService::winPoints(10, '3m', 0) === 15, '3m level 10 win is 15 points');
check(RankingService::pointsForResult('draw', 10, '3m', 0) === 7, 'draw is half of win, floored');
check(RankingService::pointsForResult('loss', 10, '3m', 10) === 0, 'loss gives zero');

$rank = RankingService::applyOutcome(1, 10, 'win', 10, '3m', 0);
check($rank['rank_tier'] === 2 && $rank['points'] === 5, 'rank-up carries overflow points');
check($rank['rank_event'] === 'rank_up', 'rank-up event is reported');

$rank = RankingService::applyOutcome(10, 495, 'win', 10, '3m', 0);
check($rank['rank_tier'] === 10 && $rank['points'] === 500, 'rank 10 points cap at 500');

echo "All engine tests passed.\n";
