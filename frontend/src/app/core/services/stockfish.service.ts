import { Injectable } from '@angular/core';

interface ActiveRequest {
  resolve: (move: string) => void;
  reject: (error: Error) => void;
  timer: ReturnType<typeof setTimeout>;
}

@Injectable({ providedIn: 'root' })
export class StockfishService {
  private worker: Worker | null = null;
  private readyPromise: Promise<void> | null = null;
  private readyResolve: (() => void) | null = null;
  private readyReject: ((error: Error) => void) | null = null;
  private active: ActiveRequest | null = null;

  initialize(): Promise<void> {
    if (this.readyPromise !== null) {
      return this.readyPromise;
    }

    this.readyPromise = new Promise<void>((resolve, reject) => {
      this.readyResolve = resolve;
      this.readyReject = reject;

      try {
        const worker = new Worker('/assets/stockfish/stockfish-19-lite-single.js');
        this.worker = worker;
        worker.onmessage = (event: MessageEvent<unknown>) => this.handleMessage(event.data);
        worker.onerror = (event: ErrorEvent) => {
          this.fail(new Error(event.message || 'Stockfish worker failed to load.'));
        };
        worker.postMessage('uci');
      } catch (error) {
        this.fail(
          error instanceof Error ? error : new Error('Stockfish worker could not be created.'),
        );
      }
    });

    const timeout = setTimeout(() => {
      if (this.readyPromise !== null) {
        this.fail(new Error('Stockfish did not become ready in time.'));
      }
    }, 20000);

    const ready = this.readyPromise;
    ready.then(
      () => clearTimeout(timeout),
      () => clearTimeout(timeout),
    );
    return ready;
  }

  async bestMove(fen: string, level: number, movetimeMs: number): Promise<string> {
    await this.initialize();

    if (this.worker === null) {
      throw new Error('Stockfish is not available.');
    }

    if (this.active !== null) {
      this.finishActive(new Error('Stockfish request superseded.'));
    }

    const skill = (level - 1) * 2;
    const safeMovetime = Math.max(50, Math.round(movetimeMs));

    return new Promise<string>((resolve, reject) => {
      const timer = setTimeout(
        () => {
          this.finishActive(new Error('Stockfish did not answer in time.'));
        },
        Math.max(5000, safeMovetime + 6000),
      );

      this.active = { resolve, reject, timer };
      this.worker?.postMessage(`setoption name Skill Level value ${skill}`);
      this.worker?.postMessage(`position fen ${fen}`);
      this.worker?.postMessage(`go movetime ${safeMovetime}`);
    });
  }

  destroy(): void {
    this.finishActive(new Error('Stockfish was stopped.'));
    this.worker?.terminate();
    this.worker = null;
    this.readyPromise = null;
    this.readyResolve = null;
    this.readyReject = null;
  }

  private handleMessage(data: unknown): void {
    const text = typeof data === 'string' ? data : String(data);
    for (const rawLine of text.split(/\r?\n/)) {
      const line = rawLine.trim();
      if (line === '') {
        continue;
      }

      if (line.startsWith('bestmove')) {
        const move = line.split(/\s+/)[1] ?? '';
        if (move === '' || move === '(none)') {
          this.finishActive(new Error('Stockfish returned no move.'));
        } else {
          this.finishActive(null, move);
        }
        continue;
      }

      if (line === 'uciok') {
        this.worker?.postMessage('isready');
        continue;
      }

      if (line === 'readyok') {
        this.readyResolve?.();
        this.readyResolve = null;
        this.readyReject = null;
      }
    }
  }

  private finishActive(error: Error | null, move?: string): void {
    const active = this.active;
    if (active === null) {
      return;
    }

    clearTimeout(active.timer);
    this.active = null;
    if (error !== null) {
      active.reject(error);
    } else {
      active.resolve(move ?? '');
    }
  }

  private fail(error: Error): void {
    this.readyReject?.(error);
    this.readyResolve = null;
    this.readyReject = null;
    this.readyPromise = null;
    this.finishActive(error);
    this.worker?.terminate();
    this.worker = null;
  }
}
