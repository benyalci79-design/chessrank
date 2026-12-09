# ChessRank end-to-end API smoke test.
# Run from the repository root after: docker compose up --build
$ErrorActionPreference = 'Stop'

$base = 'http://localhost:8080/api'
$stamp = [DateTimeOffset]::UtcNow.ToUnixTimeMilliseconds()
$username = "smoke$stamp"
$email = "smoke$stamp@example.com"
$password = 'Password123!'
$script:passed = 0
$script:failed = 0

function Assert-Check {
    param([bool]$Condition, [string]$Label, [object]$Detail = $null)
    if ($Condition) {
        Write-Output "PASS  $Label"
        $script:passed++
    } else {
        Write-Output "FAIL  $Label"
        if ($null -ne $Detail) {
            Write-Output ($Detail | ConvertTo-Json -Depth 12 -Compress)
        }
        $script:failed++
    }
}

function Invoke-Curl {
    param(
        [string]$Method,
        [string]$Path,
        [object]$Body = $null,
        [string]$Token = $null
    )

    $bodyFile = Join-Path $env:TEMP ("chessrank-body-" + [guid]::NewGuid().ToString('N') + '.json')
    $outFile = Join-Path $env:TEMP ("chessrank-out-" + [guid]::NewGuid().ToString('N') + '.json')
    $curlArgs = @('-sS', '-o', $outFile, '-w', '%{http_code}', '-X', $Method, "$base$Path")

    if ($null -ne $Body) {
        $json = $Body | ConvertTo-Json -Depth 10 -Compress
        [IO.File]::WriteAllText($bodyFile, $json, [Text.UTF8Encoding]::new($false))
        $curlArgs += @('-H', 'Content-Type: application/json', '--data-binary', "@$bodyFile")
    }
    if (-not [string]::IsNullOrWhiteSpace($Token)) {
        $curlArgs += @('-H', "Authorization: Bearer $Token")
    }

    $status = & curl.exe @curlArgs
    $content = if (Test-Path $outFile) { Get-Content -Raw -LiteralPath $outFile } else { '' }
    $parsed = $null
    if (-not [string]::IsNullOrWhiteSpace($content)) {
        try { $parsed = $content | ConvertFrom-Json } catch { $parsed = $content }
    }

    Remove-Item -Force -ErrorAction SilentlyContinue $bodyFile, $outFile
    return [pscustomobject]@{ Status = [int]$status; Body = $parsed; Raw = $content }
}

function New-Pgn {
    param([string]$Result, [string]$Moves, [string]$White = 'Player', [string]$Black = 'Stockfish')
    @"
[Event "ChessRank smoke test"]
[Site "localhost"]
[Date "2026.12.09"]
[Round "1"]
[White "$White"]
[Black "$Black"]
[Result "$Result"]

$Moves $Result
"@
}

Write-Output '--- auth ---'
$signup = Invoke-Curl -Method POST -Path '/auth/signup' -Body @{
    username = $username
    email = $email
    password = $password
}
Assert-Check ($signup.Status -eq 201) 'signup returns 201' $signup
Assert-Check ($signup.Body.user.username -eq $username) 'signup returns the user'
Assert-Check ($null -ne $signup.Body.token -and $signup.Body.token.Length -eq 64) 'signup returns a 64-character token'
Assert-Check ($signup.Body.user.rank_tier -eq 1 -and $signup.Body.user.points -eq 0) 'new account starts at Rookie with 0 points'
$token = $signup.Body.token

$duplicate = Invoke-Curl -Method POST -Path '/auth/signup' -Body @{
    username = "${username}_x"
    email = $email
    password = $password
}
Assert-Check ($duplicate.Status -eq 409 -and $duplicate.Body.error.code -eq 'EMAIL_TAKEN') 'duplicate email rejected with EMAIL_TAKEN'

$badLogin = Invoke-Curl -Method POST -Path '/auth/login' -Body @{ email = $email; password = 'wrong-password' }
Assert-Check ($badLogin.Status -eq 401 -and $badLogin.Body.error.code -eq 'INVALID_CREDENTIALS') 'wrong password rejected'

$login = Invoke-Curl -Method POST -Path '/auth/login' -Body @{ email = $email; password = $password }
Assert-Check ($login.Status -eq 200 -and $login.Body.token.Length -eq 64) 'login returns a token'
$token = $login.Body.token

$noToken = Invoke-Curl -Method GET -Path '/me'
Assert-Check ($noToken.Status -eq 401 -and $noToken.Body.error.code -eq 'AUTH_REQUIRED') 'GET /me without token is rejected'

$me = Invoke-Curl -Method GET -Path '/me' -Token $token
Assert-Check ($me.Status -eq 200) 'GET /me returns 200'
Assert-Check ($me.Body.rank.tier -eq 1 -and $me.Body.rank.threshold -eq 20) 'GET /me exposes rank data and thresholds'
Assert-Check (($me.Body.thresholds -join ',') -eq '20,45,75,110,150,195,250,320,405,500') 'GET /me exposes the full threshold table'

Write-Output '--- scoring ---'

$winUntimed = Invoke-Curl -Method POST -Path '/matches' -Token $token -Body @{
    bot_level = 1
    player_color = 'white'
    time_control = 'untimed'
    increment_seconds = 0
    result = 'win'
    end_reason = 'checkmate'
    pgn = New-Pgn -Result '1-0' -Moves '1. e4 f6 2. d4 g5 3. Qh5#' -White $username -Black 'Stockfish Lv.1'
}
Assert-Check ($winUntimed.Status -eq 201) 'untimed win accepted' $winUntimed
Assert-Check ($winUntimed.Body.points_delta -eq 3) 'untimed level 1 win awards 3 points'
Assert-Check ($winUntimed.Body.user.points -eq 3 -and $winUntimed.Body.user.rank_tier -eq 1) 'untimed win adds 3 points at Rookie'

$loss = Invoke-Curl -Method POST -Path '/matches' -Token $token -Body @{
    bot_level = 10
    player_color = 'white'
    time_control = '3m'
    increment_seconds = 10
    result = 'loss'
    end_reason = 'resign'
    pgn = New-Pgn -Result '0-1' -Moves '1. e4 e5 2. Nf3 Nc6' -White $username -Black 'Stockfish Lv.10'
}
Assert-Check ($loss.Status -eq 201) 'resignation loss accepted'
Assert-Check ($loss.Body.points_delta -eq 0 -and $loss.Body.user.points -eq 3) 'loss never changes points'

$draw = Invoke-Curl -Method POST -Path '/matches' -Token $token -Body @{
    bot_level = 10
    player_color = 'white'
    time_control = '3m'
    increment_seconds = 0
    result = 'draw'
    end_reason = 'draw'
    pgn = New-Pgn -Result '1/2-1/2' -Moves '1. Nf3 Nf6 2. Ng1 Ng8 3. Nf3 Nf6 4. Ng1 Ng8' -White $username -Black 'Stockfish Lv.10'
}
Assert-Check ($draw.Status -eq 201) 'threefold repetition draw accepted' $draw
Assert-Check ($draw.Body.points_delta -eq 7) 'draw awards floor(15 / 2) = 7 points'
Assert-Check ($draw.Body.user.points -eq 10) 'draw adds 7 points at Rookie'

$timeoutLoss = Invoke-Curl -Method POST -Path '/matches' -Token $token -Body @{
    bot_level = 5
    player_color = 'white'
    time_control = '10m'
    increment_seconds = 2
    result = 'loss'
    end_reason = 'timeout'
    pgn = New-Pgn -Result '0-1' -Moves '1. d4 d5 2. c4 e6' -White $username -Black 'Stockfish Lv.5'
}
Assert-Check ($timeoutLoss.Status -eq 201) 'timeout loss accepted'
Assert-Check ($timeoutLoss.Body.points_delta -eq 0 -and $timeoutLoss.Body.user.points -eq 10) 'timeout loss keeps points'

$rankWin1 = Invoke-Curl -Method POST -Path '/matches' -Token $token -Body @{
    bot_level = 10
    player_color = 'white'
    time_control = '10m'
    increment_seconds = 10
    result = 'win'
    end_reason = 'checkmate'
    pgn = New-Pgn -Result '1-0' -Moves '1. e4 f6 2. d4 g5 3. Qh5#' -White $username -Black 'Stockfish Lv.10'
}
Assert-Check ($rankWin1.Status -eq 201) 'level 10 timed win accepted'
Assert-Check ($rankWin1.Body.points_delta -eq 13) '10m level 10 +10s win awards round(10.5) + 2 = 13 points'
Assert-Check ($rankWin1.Body.rank_event -eq 'rank_up' -and $rankWin1.Body.rank_up_to -eq 2) 'crossing 20 points triggers rank_up to tier 2'
Assert-Check ($rankWin1.Body.user.rank_tier -eq 2 -and $rankWin1.Body.user.points -eq 3) 'overflow points carry into the new rank (23 - 20 = 3)'

$rankWin2 = Invoke-Curl -Method POST -Path '/matches' -Token $token -Body @{
    bot_level = 10
    player_color = 'white'
    time_control = '3m'
    increment_seconds = 0
    result = 'win'
    end_reason = 'checkmate'
    pgn = New-Pgn -Result '1-0' -Moves '1. e4 f6 2. d4 g5 3. Qh5#' -White $username -Black 'Stockfish Lv.10'
}
Assert-Check ($rankWin2.Status -eq 201) '3m level 10 win accepted'
Assert-Check ($rankWin2.Body.points_delta -eq 15) '3m level 10 win awards 15 points'
Assert-Check ($rankWin2.Body.user.rank_tier -eq 2 -and $rankWin2.Body.user.points -eq 18) 'points accumulate inside tier 2'

Write-Output '--- validation ---'

$badLevel = Invoke-Curl -Method POST -Path '/matches' -Token $token -Body @{
    bot_level = 11
    player_color = 'white'
    time_control = 'untimed'
    increment_seconds = 0
    result = 'win'
    end_reason = 'resign'
    pgn = New-Pgn -Result '1-0' -Moves '1. e4 e5'
}
Assert-Check ($badLevel.Status -eq 422 -and $badLevel.Body.error.code -eq 'INVALID_BOT_LEVEL') 'bot level outside 1-10 rejected'

$badPgn = Invoke-Curl -Method POST -Path '/matches' -Token $token -Body @{
    bot_level = 1
    player_color = 'white'
    time_control = 'untimed'
    increment_seconds = 0
    result = 'win'
    end_reason = 'resign'
    pgn = New-Pgn -Result '1-0' -Moves '1. e5 e4'
}
Assert-Check ($badPgn.Status -eq 422 -and $badPgn.Body.error.code -eq 'INVALID_PGN') 'illegal PGN rejected'

$mismatch = Invoke-Curl -Method POST -Path '/matches' -Token $token -Body @{
    bot_level = 1
    player_color = 'white'
    time_control = '10m'
    increment_seconds = 0
    result = 'win'
    end_reason = 'checkmate'
    pgn = New-Pgn -Result '0-1' -Moves '1. f3 e5 2. g4 Qh4#'
}
Assert-Check ($mismatch.Status -eq 422 -and $mismatch.Body.error.code -eq 'RESULT_MISMATCH') 'result/PGN mismatch rejected'

$history = Invoke-Curl -Method GET -Path '/matches?limit=10' -Token $token
Assert-Check ($history.Status -eq 200 -and $history.Body.matches.Count -eq 6) 'GET /api/matches returns the six recorded matches'
Assert-Check ($history.Body.matches[0].result -eq 'win') 'history is newest first'

Write-Output ''
Write-Output "Smoke test finished: $script:passed passed, $script:failed failed."
if ($script:failed -gt 0) {
    exit 1
}
