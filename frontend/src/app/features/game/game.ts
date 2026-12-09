import {
  AfterViewInit,
  Component,
  ElementRef,
  OnDestroy,
  computed,
  inject,
  signal,
  viewChild,
} from '@angular/core';
import { ActivatedRoute, Router } from '@angular/router';
import { Chessground } from '@lichess-org/chessground';
import type { Api } from '@lichess-org/chessground/api';
import type { Key } from '@lichess-org/chessground/types';
import { Chess, Move, PieceSymbol, Square } from 'chess.js';
import { firstValueFrom } from 'rxjs';
import { RankBadgeComponent } from '../../core/components/rank-badge/rank-badge';
import { TranslatePipe } from '../../core/i18n/translate.pipe';
import { TranslateService } from '../../core/i18n/translate.service';
import {
  BoardColor,
  ColorChoice,
  EndReason,
  GameConfig,
  GameResult,
  MatchSubmission,
  TimeControl,
} from '../../core/models';
import { ApiService } from '../../core/services/api.service';
import { AuthService } from '../../core/services/auth.service';
import { StockfishService } from '../../core/services/stockfish.service';

type Phase = 'setup' | 'playing' | 'over';

interface PromotionRequest {
  from: Key;
  to: Key;
}

interface EndState {
  result: GameResult;
  reason: EndReason;
  saving: boolean;
  errorCode: string | null;
  pointsDelta: number | null;
  rankUpTo: number | null;
  ranksGained: number;
}

interface MovePair {
  number: number;
  white?: string;
  black?: string;
}

const FALLBACK_RANK_KEYS = [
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

@Component({
  selector: 'app-game',
  standalone: true,
  imports: [TranslatePipe, RankBadgeComponent],
  templateUrl: './game.html',
  styleUrl: './game.css',
})
export class GameComponent implements AfterViewInit, OnDestroy {
  private readonly api = inject(ApiService);
  private readonly auth = inject(AuthService);
  private readonly router = inject(Router);
  private readonly route = inject(ActivatedRoute);
  private readonly stockfish = inject(StockfishService);
  protected readonly translate = inject(TranslateService);

  private readonly boardHost = viewChild.required<ElementRef<HTMLDivElement>>('board');
  private readonly autoStart: boolean;
  private chess = new Chess();
  private ground: Api | null = null;
  private clockTimer: ReturnType<typeof setInterval> | null = null;
  private lastTick = 0;
  private pendingSubmission: MatchSubmission | null = null;
  private submitting = false;
  private gameGeneration = 0;
  private engineFailed = false;
  private destroyed = false;

  protected readonly phase = signal<Phase>('setup');
  protected readonly config = signal<GameConfig>({
    color: 'random',
    botLevel: 1,
    timeControl: 'untimed',
    increment: 0,
  });
  protected readonly playerColor = signal<BoardColor>('white');
  protected readonly orientation = signal<BoardColor>('white');
  protected readonly botLevel = signal(1);
  protected readonly turn = signal<'w' | 'b'>('w');
  protected readonly thinking = signal(false);
  protected readonly engineLoading = signal(false);
  protected readonly engineNotice = signal<string | null>(null);
  protected readonly moves = signal<{ san: string; color: 'w' | 'b' }[]>([]);
  protected readonly lastMove = signal<Key[] | undefined>(undefined);
  protected readonly inCheck = signal(false);
  protected readonly timed = signal(false);
  protected readonly whiteMs = signal(0);
  protected readonly blackMs = signal(0);
  protected readonly promotion = signal<PromotionRequest | null>(null);
  protected readonly resignOpen = signal(false);
  protected readonly endState = signal<EndState | null>(null);
  protected readonly rankNames = signal<string[]>([]);

  protected readonly levels = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10];
  protected readonly increments = [0, 2, 5, 10];
  protected readonly colorOptions: ColorChoice[] = ['white', 'black', 'random'];
  protected readonly timeOptions: TimeControl[] = ['untimed', '10m', '3m'];
  protected readonly promotionPieces: {
    value: 'q' | 'r' | 'b' | 'n';
    labelKey: string;
    glyph: string;
  }[] = [
    { value: 'q', labelKey: 'game.promoteQueen', glyph: '♕' },
    { value: 'r', labelKey: 'game.promoteRook', glyph: '♖' },
    { value: 'b', labelKey: 'game.promoteBishop', glyph: '♗' },
    { value: 'n', labelKey: 'game.promoteKnight', glyph: '♘' },
  ];

  protected readonly turnColor = computed<BoardColor>(() =>
    this.turn() === 'w' ? 'white' : 'black',
  );
  protected readonly opponentColor = computed<BoardColor>(() =>
    this.playerColor() === 'white' ? 'black' : 'white',
  );
  protected readonly isPlayerTurn = computed(() => this.turnColor() === this.playerColor());
  protected readonly canPlayerMove = computed(
    () =>
      this.phase() === 'playing' &&
      this.isPlayerTurn() &&
      !this.thinking() &&
      this.promotion() === null &&
      !this.resignOpen(),
  );
  protected readonly movePairs = computed<MovePair[]>(() => {
    const moves = this.moves();
    const pairs: MovePair[] = [];
    for (let index = 0; index < moves.length; index += 2) {
      pairs.push({
        number: index / 2 + 1,
        white: moves[index]?.san,
        black: moves[index + 1]?.san,
      });
    }
    return pairs;
  });
  protected readonly statusKey = computed(() => {
    if (this.phase() === 'over') {
      return 'game.gameOver';
    }
    if (this.thinking()) {
      return 'game.thinking';
    }
    return this.isPlayerTurn() ? 'game.yourTurn' : 'game.botTurn';
  });
  protected readonly opponentMs = computed(() =>
    this.opponentColor() === 'white' ? this.whiteMs() : this.blackMs(),
  );
  protected readonly playerMs = computed(() =>
    this.playerColor() === 'white' ? this.whiteMs() : this.blackMs(),
  );
  protected readonly playerName = computed(() => this.auth.user()?.username ?? '—');
  protected readonly rankUpMessage = computed(() => {
    this.translate.lang();
    const end = this.endState();
    if (end === null || end.rankUpTo === null) {
      return '';
    }
    const rank = this.rankLabel(end.rankUpTo);
    return end.ranksGained > 1
      ? this.translate.instant('game.rankUpMulti', { count: end.ranksGained, rank })
      : this.translate.instant('game.rankUpText', { rank });
  });

  constructor() {
    const params = this.route.snapshot.queryParamMap;
    const color = params.get('color');
    const time = params.get('time');
    const level = Number(params.get('level') ?? '1');
    const increment = Number(params.get('inc') ?? '0');

    this.config.set({
      color: this.isColorChoice(color) ? color : 'random',
      botLevel: Number.isInteger(level) && level >= 1 && level <= 10 ? level : 1,
      timeControl: this.isTimeControl(time) ? time : 'untimed',
      increment: this.increments.includes(increment) ? increment : 0,
    });
    const selected = this.config();
    if (selected.timeControl === 'untimed') {
      this.config.update((config) => ({ ...config, increment: 0 }));
    }
    this.autoStart = params.get('autostart') === '1';

    void firstValueFrom(this.api.me())
      .then((me) => {
        this.rankNames.set(me.rank_names);
        this.auth.setUser(me.user);
      })
      .catch(() => {
        // The guard and interceptor handle expired sessions; rank labels have a local fallback.
      });
  }

  ngAfterViewInit(): void {
    this.ground = Chessground(this.boardHost().nativeElement, {
      fen: this.chess.fen(),
      orientation: 'white',
      turnColor: 'white',
      movable: {
        free: false,
        color: undefined,
        dests: new Map<Key, Key[]>(),
        events: {
          after: (orig, dest) => this.onBoardMove(orig, dest),
        },
      },
      draggable: { enabled: true, showGhost: true },
      selectable: { enabled: true },
      highlight: { lastMove: true, check: true },
      animation: { enabled: true, duration: 180 },
      coordinates: false,
      viewOnly: false,
    });

    if (this.autoStart) {
      this.startGame();
    }
  }

  ngOnDestroy(): void {
    this.destroyed = true;
    this.stopClock();
    this.ground?.destroy();
    this.stockfish.destroy();
  }

  protected setConfigColor(color: ColorChoice): void {
    this.config.update((config) => ({ ...config, color }));
  }

  protected setConfigLevel(event: Event): void {
    const level = Number((event.target as HTMLSelectElement).value);
    if (Number.isInteger(level) && level >= 1 && level <= 10) {
      this.config.update((config) => ({ ...config, botLevel: level }));
    }
  }

  protected setConfigTime(timeControl: TimeControl): void {
    this.config.update((config) => ({
      ...config,
      timeControl,
      increment: timeControl === 'untimed' ? 0 : config.increment,
    }));
  }

  protected setConfigIncrement(event: Event): void {
    const increment = Number((event.target as HTMLSelectElement).value);
    if (this.increments.includes(increment)) {
      this.config.update((config) => ({ ...config, increment }));
    }
  }

  protected startGame(): void {
    if (this.phase() === 'playing') {
      return;
    }

    const config = this.config();
    const resolvedColor: BoardColor =
      config.color === 'random' ? (Math.random() < 0.5 ? 'white' : 'black') : config.color;

    this.gameGeneration++;
    this.chess = new Chess();
    this.pendingSubmission = null;
    this.engineFailed = false;
    this.engineNotice.set(null);
    this.playerColor.set(resolvedColor);
    this.orientation.set(resolvedColor);
    this.botLevel.set(config.botLevel);
    this.turn.set('w');
    this.thinking.set(false);
    this.moves.set([]);
    this.lastMove.set(undefined);
    this.inCheck.set(false);
    this.promotion.set(null);
    this.resignOpen.set(false);
    this.endState.set(null);

    if (config.timeControl === 'untimed') {
      this.timed.set(false);
      this.whiteMs.set(0);
      this.blackMs.set(0);
    } else {
      const base = config.timeControl === '10m' ? 600_000 : 180_000;
      this.timed.set(true);
      this.whiteMs.set(base);
      this.blackMs.set(base);
    }

    this.phase.set('playing');
    this.updateBoard();
    this.startClock();
    this.preloadEngine();

    if (this.opponentColor() === 'white') {
      window.setTimeout(() => this.scheduleBot(), 320);
    }
  }

  protected resetToSetup(): void {
    this.gameGeneration++;
    this.stopClock();
    this.thinking.set(false);
    this.phase.set('setup');
    this.promotion.set(null);
    this.resignOpen.set(false);
    this.endState.set(null);
    this.pendingSubmission = null;
    this.chess = new Chess();
    this.playerColor.set('white');
    this.orientation.set('white');
    this.turn.set('w');
    this.moves.set([]);
    this.lastMove.set(undefined);
    this.inCheck.set(false);
    this.timed.set(false);
    this.whiteMs.set(0);
    this.blackMs.set(0);
    this.engineNotice.set(null);
    this.updateBoard();
  }

  protected playAgain(): void {
    if (this.endState()?.saving === true) {
      return;
    }
    this.startGame();
  }

  protected goDashboard(): void {
    void this.router.navigateByUrl('/dashboard');
  }

  protected flipBoard(): void {
    this.orientation.update((color) => (color === 'white' ? 'black' : 'white'));
    this.updateBoard();
  }

  protected openResign(): void {
    if (this.phase() !== 'playing') {
      return;
    }
    this.resignOpen.set(true);
    this.updateBoard();
  }

  protected cancelResign(): void {
    this.resignOpen.set(false);
    this.lastTick = performance.now();
    this.updateBoard();
  }

  protected confirmResign(): void {
    this.resignOpen.set(false);
    this.finishGame('loss', 'resign');
  }

  protected choosePromotion(piece: 'q' | 'r' | 'b' | 'n'): void {
    const request = this.promotion();
    if (request === null) {
      return;
    }
    this.promotion.set(null);

    try {
      const move = this.chess.move({
        from: request.from,
        to: request.to,
        promotion: piece,
      });
      this.completeMove(move);
    } catch {
      this.syncBoard();
    }
  }

  protected cancelPromotion(): void {
    this.promotion.set(null);
    this.lastTick = performance.now();
    this.syncBoard();
  }

  protected retrySave(): void {
    const end = this.endState();
    if (end === null || end.saving || this.pendingSubmission === null) {
      return;
    }
    void this.submitPending();
  }

  protected formatClock(value: number): string {
    if (!this.timed()) {
      return this.translate.instant('time.untimedShort');
    }
    const seconds = Math.max(0, Math.ceil(value / 1000));
    const minutes = Math.floor(seconds / 60);
    const rest = seconds % 60;
    return `${minutes}:${rest.toString().padStart(2, '0')}`;
  }

  protected clockLow(ms: number): boolean {
    return this.timed() && ms > 0 && ms <= 20_000;
  }

  protected isActiveClock(color: BoardColor): boolean {
    return (
      this.phase() === 'playing' &&
      !this.promotion() &&
      !this.resignOpen() &&
      this.turnColor() === color
    );
  }

  protected resultTitleKey(result: GameResult): string {
    return result === 'win'
      ? 'game.resultWin'
      : result === 'loss'
        ? 'game.resultLoss'
        : 'game.resultDraw';
  }

  protected resultTextKey(result: GameResult): string {
    return result === 'win'
      ? 'game.resultWinText'
      : result === 'loss'
        ? 'game.resultLossText'
        : 'game.resultDrawText';
  }

  protected resultGlyph(result: GameResult): string {
    return result === 'win' ? '♛' : result === 'loss' ? '♟' : '½';
  }

  protected rankLabel(tier: number | null): string {
    if (tier === null) {
      return '';
    }
    const key = this.rankNames()[tier - 1] ?? FALLBACK_RANK_KEYS[tier - 1] ?? FALLBACK_RANK_KEYS[0];
    return this.translate.instant(key);
  }

  protected signedPoints(value: number | null): string {
    if (value === null) {
      return '—';
    }
    return value > 0 ? `+${value}` : String(value);
  }

  protected skillLevel(): number {
    return (this.botLevel() - 1) * 2;
  }

  protected playerColorText(): string {
    return this.translate.instant(`common.${this.playerColor()}`);
  }

  protected errorText(code: string): string {
    return this.translate.errorText(code);
  }

  protected dismissNotice(): void {
    this.engineNotice.set(null);
  }

  private onBoardMove(orig: Key, dest: Key): void {
    if (!this.canPlayerMove()) {
      this.syncBoard();
      return;
    }

    const legal = this.chess.moves({ square: orig as Square, verbose: true });
    if (legal.some((move) => move.to === dest && move.promotion !== undefined)) {
      this.promotion.set({ from: orig, to: dest });
      this.syncBoard();
      return;
    }

    try {
      const move = this.chess.move({ from: orig, to: dest });
      this.completeMove(move);
    } catch {
      this.syncBoard();
    }
  }

  private completeMove(move: Move): void {
    this.moves.update((moves) => [...moves, { san: move.san, color: move.color }]);
    this.lastMove.set([move.from as Key, move.to as Key]);
    this.turn.set(this.chess.turn());

    if (this.timed()) {
      this.addIncrement(move.color);
    }

    this.thinking.set(false);
    this.updateBoard();
    this.checkGameEnd();

    if (this.phase() === 'playing' && this.chess.turn() !== this.playerTurn()) {
      this.scheduleBot();
    }
  }

  private checkGameEnd(): void {
    if (this.phase() !== 'playing') {
      return;
    }

    if (this.chess.isCheckmate()) {
      const winner: BoardColor = this.chess.turn() === 'w' ? 'black' : 'white';
      this.finishGame(winner === this.playerColor() ? 'win' : 'loss', 'checkmate');
      return;
    }

    if (this.chess.isStalemate()) {
      this.finishGame('draw', 'stalemate');
      return;
    }

    if (
      this.chess.isInsufficientMaterial() ||
      this.chess.isThreefoldRepetition() ||
      this.chess.isDraw()
    ) {
      this.finishGame('draw', 'draw');
    }
  }

  private scheduleBot(): void {
    if (this.phase() !== 'playing' || this.destroyed || this.chess.turn() !== this.opponentTurn()) {
      return;
    }

    this.thinking.set(true);
    this.updateBoard();
    const generation = this.gameGeneration;
    void this.performBotMove(generation);
  }

  private async performBotMove(generation: number): Promise<void> {
    const level = this.botLevel();
    const weakChance = level === 1 ? 0.45 : level === 2 ? 0.3 : level === 3 ? 0.15 : 0;

    try {
      let move: Move | null = null;

      if (this.engineFailed || Math.random() < weakChance || this.remainingForBot() < 300) {
        await this.wait(280 + Math.random() * 280);
        if (generation !== this.gameGeneration) {
          return;
        }
        move = this.randomLegalMove();
      } else {
        const movetime = this.movetimeForBot();
        const uci = await this.stockfish.bestMove(this.chess.fen(), level, movetime);
        if (generation !== this.gameGeneration || this.phase() !== 'playing' || this.destroyed) {
          return;
        }
        move = this.chess.move({
          from: uci.slice(0, 2),
          to: uci.slice(2, 4),
          promotion: uci.length > 4 ? (uci[4] as PieceSymbol) : undefined,
        });
      }

      if (generation !== this.gameGeneration || this.phase() !== 'playing' || this.destroyed) {
        return;
      }
      if (move === null) {
        this.thinking.set(false);
        return;
      }

      this.thinking.set(false);
      this.completeMove(move);
    } catch {
      if (generation !== this.gameGeneration || this.phase() !== 'playing' || this.destroyed) {
        this.thinking.set(false);
        return;
      }

      this.engineFailed = true;
      this.engineNotice.set('game.engineError');
      await this.wait(250);
      if (generation !== this.gameGeneration || this.phase() !== 'playing') {
        this.thinking.set(false);
        return;
      }
      const fallback = this.randomLegalMove();
      this.thinking.set(false);
      if (fallback !== null && this.phase() === 'playing') {
        this.completeMove(fallback);
      }
    } finally {
      if (this.phase() !== 'playing') {
        this.thinking.set(false);
      }
    }
  }

  private randomLegalMove(): Move | null {
    const legal = this.chess.moves({ verbose: true });
    if (legal.length === 0) {
      return null;
    }
    const quiet = legal.filter((move) => move.captured === undefined);
    const pool = quiet.length > 0 ? quiet : legal;
    return pool[Math.floor(Math.random() * pool.length)] ?? null;
  }

  private movetimeForBot(): number {
    const base = 200 + this.botLevel() * 150;
    if (!this.timed()) {
      return base;
    }
    return Math.max(60, Math.min(base, this.remainingForBot() - 100));
  }

  private remainingForBot(): number {
    if (!this.timed()) {
      return Number.POSITIVE_INFINITY;
    }
    return this.chess.turn() === 'w' ? this.whiteMs() : this.blackMs();
  }

  private finishGame(result: GameResult, reason: EndReason): void {
    if (this.phase() !== 'playing') {
      return;
    }

    this.phase.set('over');
    this.thinking.set(false);
    this.resignOpen.set(false);
    this.promotion.set(null);
    this.stopClock();
    this.updateBoard();

    const pgn = this.buildPgn(result, reason);
    this.pendingSubmission = {
      bot_level: this.botLevel(),
      player_color: this.playerColor(),
      time_control: this.config().timeControl,
      increment_seconds: this.config().timeControl === 'untimed' ? 0 : this.config().increment,
      result,
      end_reason: reason,
      pgn,
    };

    this.endState.set({
      result,
      reason,
      saving: true,
      errorCode: null,
      pointsDelta: null,
      rankUpTo: null,
      ranksGained: 0,
    });

    void this.submitPending();
  }

  private async submitPending(): Promise<void> {
    const submission = this.pendingSubmission;
    const end = this.endState();
    if (submission === null || end === null || this.submitting) {
      return;
    }

    this.submitting = true;
    this.endState.update((current) =>
      current === null ? current : { ...current, saving: true, errorCode: null },
    );

    try {
      const response = await firstValueFrom(this.api.submitMatch(submission));
      if (this.destroyed) {
        return;
      }
      this.auth.setUser(response.user);
      this.endState.update((current) =>
        current === null
          ? current
          : {
              ...current,
              saving: false,
              errorCode: null,
              pointsDelta: response.points_delta,
              rankUpTo: response.rank_up_to,
              ranksGained: response.ranks_gained,
            },
      );
    } catch (error) {
      if (this.destroyed) {
        return;
      }
      this.endState.update((current) =>
        current === null
          ? current
          : { ...current, saving: false, errorCode: ApiService.errorCode(error) },
      );
    } finally {
      this.submitting = false;
    }
  }

  private buildPgn(result: GameResult, reason: EndReason): string {
    const token = this.resultToken(result);
    const username = this.auth.user()?.username ?? 'Player';
    const botName = `Stockfish Lv.${this.botLevel()}`;
    const whiteName = this.playerColor() === 'white' ? username : botName;
    const blackName = this.playerColor() === 'black' ? username : botName;
    const config = this.config();
    const timeControl =
      config.timeControl === 'untimed'
        ? '-'
        : `${config.timeControl === '10m' ? 600 : 180}+${config.increment}`;
    const date = new Date().toISOString().slice(0, 10).replaceAll('-', '.');
    const termination = reason === 'timeout' ? 'time forfeit' : 'normal';

    const headers = [
      '[Event "ChessRank Match"]',
      '[Site "ChessRank"]',
      `[Date "${date}"]`,
      '[Round "-"]',
      `[White "${whiteName}"]`,
      `[Black "${blackName}"]`,
      `[Result "${token}"]`,
      `[TimeControl "${timeControl}"]`,
      `[Termination "${termination}"]`,
    ].join('\n');

    const history = this.chess.history();
    let body = '';
    for (let index = 0; index < history.length; index++) {
      if (index % 2 === 0) {
        body += `${index / 2 + 1}. `;
      }
      body += `${history[index]} `;
    }

    return `${headers}\n\n${body}${token}\n`;
  }

  private resultToken(result: GameResult): string {
    if (result === 'draw') {
      return '1/2-1/2';
    }
    if (result === 'win') {
      return this.playerColor() === 'white' ? '1-0' : '0-1';
    }
    return this.playerColor() === 'white' ? '0-1' : '1-0';
  }

  private preloadEngine(): void {
    this.engineLoading.set(true);
    void this.stockfish
      .initialize()
      .then(() => {
        this.engineLoading.set(false);
      })
      .catch(() => {
        this.engineLoading.set(false);
        this.engineFailed = true;
      });
  }

  private startClock(): void {
    this.stopClock();
    if (!this.timed() || this.phase() !== 'playing') {
      return;
    }
    this.lastTick = performance.now();
    this.clockTimer = setInterval(() => this.tickClock(), 100);
  }

  private stopClock(): void {
    if (this.clockTimer !== null) {
      clearInterval(this.clockTimer);
      this.clockTimer = null;
    }
  }

  private tickClock(): void {
    const now = performance.now();
    const delta = now - this.lastTick;
    this.lastTick = now;

    if (
      !this.timed() ||
      this.phase() !== 'playing' ||
      this.promotion() !== null ||
      this.resignOpen()
    ) {
      return;
    }

    const side = this.chess.turn();
    const current = side === 'w' ? this.whiteMs() : this.blackMs();
    const next = Math.max(0, current - delta);
    if (side === 'w') {
      this.whiteMs.set(next);
    } else {
      this.blackMs.set(next);
    }

    if (next <= 0) {
      const winner: BoardColor = side === 'w' ? 'black' : 'white';
      this.finishGame(winner === this.playerColor() ? 'win' : 'loss', 'timeout');
    }
  }

  private addIncrement(color: 'w' | 'b'): void {
    const increment = this.config().increment * 1000;
    if (increment <= 0) {
      return;
    }
    if (color === 'w') {
      this.whiteMs.update((value) => value + increment);
    } else {
      this.blackMs.update((value) => value + increment);
    }
  }

  private updateBoard(): void {
    if (this.ground === null) {
      return;
    }

    this.inCheck.set(this.chess.inCheck());
    const movableColor = this.canPlayerMove() ? this.cgColor(this.playerColor()) : undefined;

    this.ground.set({
      fen: this.chess.fen(),
      orientation: this.cgColor(this.orientation()),
      turnColor: this.cgColor(this.turnColor()),
      movable: {
        free: false,
        color: movableColor,
        dests: movableColor === undefined ? new Map<Key, Key[]>() : this.legalDests(),
      },
      lastMove: this.lastMove(),
      check: this.chess.inCheck() ? this.cgColor(this.turnColor()) : false,
      animation: { enabled: true, duration: 180 },
    });
  }

  private syncBoard(): void {
    if (this.ground === null) {
      return;
    }
    this.ground.set({
      fen: this.chess.fen(),
      orientation: this.cgColor(this.orientation()),
      turnColor: this.cgColor(this.turnColor()),
      movable: { free: false, color: undefined, dests: new Map<Key, Key[]>() },
      lastMove: this.lastMove(),
      check: this.chess.inCheck() ? this.cgColor(this.turnColor()) : false,
    });
  }

  private legalDests(): Map<Key, Key[]> {
    const dests = new Map<Key, Key[]>();
    for (const move of this.chess.moves({ verbose: true })) {
      const from = move.from as Key;
      const to = move.to as Key;
      const list = dests.get(from) ?? [];
      list.push(to);
      dests.set(from, list);
    }
    return dests;
  }

  private cgColor(color: BoardColor): 'white' | 'black' {
    return color;
  }

  private playerTurn(): 'w' | 'b' {
    return this.playerColor() === 'white' ? 'w' : 'b';
  }

  private opponentTurn(): 'w' | 'b' {
    return this.playerColor() === 'white' ? 'b' : 'w';
  }

  private wait(ms: number): Promise<void> {
    return new Promise((resolve) => setTimeout(resolve, ms));
  }

  private isColorChoice(value: string | null): value is ColorChoice {
    return value === 'white' || value === 'black' || value === 'random';
  }

  private isTimeControl(value: string | null): value is TimeControl {
    return value === 'untimed' || value === '10m' || value === '3m';
  }
}
