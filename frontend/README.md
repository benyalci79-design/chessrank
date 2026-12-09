# ChessRank frontend

Angular 22 standalone application for ChessRank. It uses Chessground for the
board, chess.js for rules and Stockfish 19 (lite, single-threaded WASM) in a Web
Worker for the bot.

## Commands

```bash
npm ci
npm run copy:stockfish   # copies the worker JS/WASM into src/assets/stockfish
npm start                # ng serve on http://localhost:4200
npm run build            # production build in dist/frontend/browser
npm test                 # Vitest unit tests
```

The production stack is served by nginx in the Docker image. `nginx.conf`
proxies `/api` to the `backend` service and uses the Angular SPA fallback.

The app expects an API at `/api`, so use the root `docker compose up --build`
command for the complete application, or put a dev proxy in front of `ng serve`.
