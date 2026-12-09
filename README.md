# ChessRank

ChessRank is a full-stack chess ladder: play Stockfish at ten difficulty levels,
earn points for wins and draws, and climb from **Rookie** to **Grandmaster**.
The interface is available in English, Turkish and Spanish.

- **Backend:** plain PHP 8.3 + PDO + MySQL 8.0, nginx + php-fpm
- **Frontend:** Angular 22 standalone components, Chessground, chess.js
- **Bot:** Stockfish 19 lite (single-threaded WASM) in a Web Worker
- **Infrastructure:** Docker Compose, one published port: `8080`
- **Repository:** https://github.com/benyalci79-design/chessrank

## Quick start

```bash
docker compose up --build
```

Open **http://localhost:8080**, create an account and start a match. The command
works without a `.env` file because Compose has local-development defaults. To
use your own credentials:

```bash
cp .env.example .env
# edit .env, then:
docker compose up --build
```

Database data is kept in the `db_data` Docker volume. To start from a clean
database (re-running `schema.sql`):

```bash
docker compose down -v
docker compose up --build
```

## Services

| Service    | Image                            | Purpose                                                | Host port |
| ---------- | -------------------------------- | ------------------------------------------------------ | --------- |
| `db`       | `mysql:8.0`                      | MySQL database, healthcheck, named volume, init schema | none      |
| `backend`  | `php:8.3-fpm-alpine` + nginx     | PHP-FPM API behind an internal nginx on `8080`         | none      |
| `frontend` | Node build → `nginx:1.27-alpine` | Angular static app, `/api` reverse proxy, SPA fallback | **8080**  |

`frontend/nginx.conf` proxies all `/api` requests to `backend:8080` and serves
Angular routes with `try_files $uri $uri/ /index.html`.

## Environment variables

| Variable              | Default               | Description                   |
| --------------------- | --------------------- | ----------------------------- |
| `APP_PORT`            | `8080`                | Published host port           |
| `MYSQL_DATABASE`      | `chessrank`           | Database name                 |
| `MYSQL_USER`          | `chessrank`           | Application database user     |
| `MYSQL_PASSWORD`      | `change_me_chessrank` | Application database password |
| `MYSQL_ROOT_PASSWORD` | `change_me_root`      | MySQL root password           |
| `TOKEN_TTL_DAYS`      | `7`                   | API token lifetime in days    |
| `APP_ENV`             | `production`          | Application environment label |

All variables are passed to containers by Docker Compose; the committed
`.env.example` documents the required settings. `.env` is gitignored.

## Database

`backend/sql/schema.sql` is mounted into `/docker-entrypoint-initdb.d` and runs
automatically when the MySQL volume is first created.

- `users` — unique username/email, bcrypt hash, rank tier, current rank progress
- `api_tokens` — SHA-256 hashes of API tokens, 7-day expiry
- `matches` — one row per finished game, including PGN, result, rank before/after

API tokens are created with `random_bytes(32)`, returned once to the client and
stored only as `hash('sha256', $token)`. Passwords use `password_hash()` with
bcrypt and `password_verify()`.

## API

Base URL: `/api`. Protected endpoints require:

```http
Authorization: Bearer <token>
```

| Method | Path                    | Auth | Description                                        |
| ------ | ----------------------- | ---- | -------------------------------------------------- |
| `POST` | `/api/auth/signup`      | no   | `{username,email,password}` → `201 {token,user}`   |
| `POST` | `/api/auth/login`       | no   | `{email,password}` → `200 {token,user}`            |
| `GET`  | `/api/me`               | yes  | User, rank progress, thresholds and rank-name keys |
| `POST` | `/api/matches`          | yes  | Validate and save a match; update points/rank      |
| `GET`  | `/api/matches?limit=10` | yes  | Most recent matches (limit 1–50)                   |
| `GET`  | `/api/health`           | no   | Database/API health                                |

### `POST /api/matches`

```json
{
  "bot_level": 10,
  "player_color": "white",
  "time_control": "10m",
  "increment_seconds": 10,
  "result": "win",
  "end_reason": "checkmate",
  "pgn": "[Event \"ChessRank Match\"]\n... 1. e4 f6 2. d4 g5 3. Qh5# 1-0"
}
```

Response:

```json
{
  "match": { "id": 42, "...": "..." },
  "user": { "rank_tier": 2, "points": 3, "...": "..." },
  "points_delta": 13,
  "rank_event": "rank_up",
  "rank_up_to": 2,
  "ranks_gained": 1
}
```

The server validates all fields, replays the PGN move by move, checks that the
PGN result matches the submitted result, and verifies checkmate/stalemate/draw
terminations. Invalid or inconsistent records return `422`.

All errors use the same shape:

```json
{ "error": { "code": "INVALID_PGN", "message": "Illegal move ..." } }
```

The Angular UI translates `error.code`; backend messages are not displayed.

## Points and ranks

All scoring is calculated on the server. Losing never changes points and no
rank can go down.

```text
win_points = round(time_base × (0.5 + 0.1 × bot_level)) + increment_bonus
draw_points = floor(win_points / 2)
loss_points = 0

time_base:       untimed 5 | 10m 7 | 3m 10
increment_bonus: 0s → 0 | 2s → 0 | 5s → 1 | 10s → 2 (timed only)
```

Examples: untimed level 1 = 3 points; 10m level 10 +10s = 13 points;
3m level 10 = 15 points; draw in that 3m game = 7 points.

Each rank is completed by earning the threshold below. On promotion, overflow
points carry into the next rank. Rank 10 caps at 500 points and its progress bar
shows **MAX**.

| Tier | Rank                 | Threshold |
| ---: | -------------------- | --------: |
|    1 | Rookie               |        20 |
|    2 | Novice               |        45 |
|    3 | Amateur              |        75 |
|    4 | Player               |       110 |
|    5 | Skilled              |       150 |
|    6 | Expert               |       195 |
|    7 | Candidate Master     |       250 |
|    8 | Master               |       320 |
|    9 | International Master |       405 |
|   10 | Grandmaster          |       500 |

The threshold table lives only in `RankingService::THRESHOLDS` in PHP and is
exposed to Angular through `/api/me`. Rank names are translation keys such as
`ranks.candidate_master`.

## Bot

- All levels 1–10 are always available.
- Skill Level = `(level - 1) * 2` (level 1 → 0, level 10 → 20).
- Move time = `200 ms + level × 150 ms`, capped below the remaining clock.
- Levels 1–3 additionally choose a random quiet legal move with 45% / 30% / 15%
  probability for weaker, more human-like play.
- Stockfish runs in a dedicated Web Worker, so the UI thread is never blocked.
- The worker JS and WASM are copied from the npm package into
  `src/assets/stockfish` by `frontend/scripts/copy-stockfish.mjs` before each
  build. The Docker build does this automatically.

## Internationalisation

`frontend/src/assets/i18n/en.json`, `tr.json` and `es.json` contain every UI
string, rank name, result, end reason and API error code. `TranslateService`
loads the selected language via `fetch`, caches it, and updates the UI without a
page reload. The selection is stored in `localStorage` under `chessrank.lang`.
Dates use `Intl.DateTimeFormat` with the matching locale.

## Verification

Run these after `docker compose up --build`:

```powershell
# 33 end-to-end API checks: signup, login, /me, scoring, rank-up,
# losses, draws, timed games, validation and history.
powershell -NoProfile -ExecutionPolicy Bypass -File tests/smoke-test.ps1

# PHP chess engine, PGN validator and ranking unit checks.
docker run --rm -v "${PWD}/backend:/app" -w /app php:8.3-cli php tests/engine_test.php

# Angular production build and unit tests.
cd frontend
npm run build
npm test
```

Verified during development:

- `docker compose up --build` brought up `db`, `backend` and `frontend`; all
  healthchecks passed.
- API smoke test: 33/33 checks passed, including a rank-up at tier 2 with
  overflow points and negative validation cases.
- PGN engine tests cover checkmate, threefold draw, resignation, timeout,
  en passant, castling, promotion, stalemate, fifty-move and insufficient
  material.
- Browser tests with Playwright/Chrome covered signup, login persistence,
  dashboard, language switching, a live Stockfish game, move history, clocks,
  resignation, match persistence, the result modal, rank-up display and mobile
  layout at 390 px.

## Assumptions

1. **Points are progress inside the current rank.** When a threshold is reached,
   the tier advances and the overflow becomes progress in the new tier. This is
   why `/api/me` returns `points` together with `rank.threshold`.
2. Rank 10 is the final rank. Its 500-point bar can fill and show MAX; later
   wins still report their formula-based `points_delta`, while stored points stay
   capped at 500.
3. Random color is resolved by the client before posting, so the stored values
   are always `white` or `black`.
4. Timed games use 600 seconds for `10m` and 180 seconds for `3m`. The clock is
   client-side and starts when the game starts; increments are applied to the
   side that just moved.
5. Untimed matches force `increment_seconds` to `0`.
6. Custom starting positions in PGN are rejected. All validated games start from
   the standard position.
7. A loss (including timeout or resignation) never changes points.
8. The bundled Stockfish is the **lite, single-threaded** build so it runs
   without cross-origin isolation headers. The full 94 MB engine is intentionally
   not shipped.
9. The app uses a dependency-free custom i18n service rather than ngx-translate.
10. Compose defaults are development credentials. Production deployments should
    create a `.env` from `.env.example` and change all passwords.

## Project structure

```text
chessrank/
├─ docker-compose.yml
├─ .env.example
├─ README.md
├─ tests/
│  └─ smoke-test.ps1
├─ backend/
│  ├─ Dockerfile
│  ├─ nginx.conf
│  ├─ supervisord.conf
│  ├─ public/index.php
│  ├─ sql/schema.sql
│  ├─ tests/engine_test.php
│  └─ src/
│     ├─ Chess/ChessGame.php
│     ├─ Controllers/
│     ├─ Http/
│     ├─ Middleware/AuthMiddleware.php
│     ├─ Repositories/
│     ├─ Services/
│     └─ Database.php
└─ frontend/
   ├─ Dockerfile
   ├─ nginx.conf
   ├─ angular.json
   ├─ scripts/copy-stockfish.mjs
   └─ src/
      ├─ assets/i18n/{en,tr,es}.json
      └─ app/
         ├─ core/{components,guards,i18n,interceptors,services}
         └─ features/{auth,game,dashboard}
```

## License note

Stockfish is GPL-3.0. The npm package and its license are included under
`frontend/node_modules/stockfish`; the build copies `Copying.txt` alongside the
worker assets. Application source is provided in this repository.
