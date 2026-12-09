import { Component, computed, inject, signal } from '@angular/core';
import { Router } from '@angular/router';
import { firstValueFrom } from 'rxjs';
import { RankBadgeComponent } from '../../core/components/rank-badge/rank-badge';
import { TranslatePipe } from '../../core/i18n/translate.pipe';
import { TranslateService } from '../../core/i18n/translate.service';
import { ColorChoice, GameConfig, MatchRecord, MeResponse, TimeControl } from '../../core/models';
import { ApiService } from '../../core/services/api.service';
import { AuthService } from '../../core/services/auth.service';

@Component({
  selector: 'app-dashboard',
  standalone: true,
  imports: [TranslatePipe, RankBadgeComponent],
  templateUrl: './dashboard.html',
  styleUrl: './dashboard.css',
})
export class DashboardComponent {
  private readonly api = inject(ApiService);
  private readonly auth = inject(AuthService);
  private readonly router = inject(Router);
  protected readonly translate = inject(TranslateService);

  protected readonly me = signal<MeResponse | null>(null);
  protected readonly matches = signal<MatchRecord[]>([]);
  protected readonly loading = signal(true);
  protected readonly errorCode = signal<string | null>(null);
  protected readonly config = signal<GameConfig>({
    color: 'random',
    botLevel: 1,
    timeControl: 'untimed',
    increment: 0,
  });

  protected readonly levels = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10];
  protected readonly increments = [0, 2, 5, 10];
  protected readonly colorOptions: ColorChoice[] = ['white', 'black', 'random'];
  protected readonly timeOptions: TimeControl[] = ['untimed', '10m', '3m'];

  protected readonly errorMessage = computed(() => {
    const code = this.errorCode();
    return code === null ? '' : this.translate.errorText(code);
  });

  constructor() {
    void this.load();
  }

  protected async load(): Promise<void> {
    this.loading.set(true);
    this.errorCode.set(null);

    try {
      const [me, history] = await Promise.all([
        firstValueFrom(this.api.me()),
        firstValueFrom(this.api.matches(10)),
      ]);
      this.me.set(me);
      this.matches.set(history.matches);
      this.auth.setUser(me.user);
    } catch (error) {
      this.errorCode.set(ApiService.errorCode(error));
    } finally {
      this.loading.set(false);
    }
  }

  protected setColor(color: ColorChoice): void {
    this.config.update((config) => ({ ...config, color }));
  }

  protected setBotLevel(event: Event): void {
    const level = Number((event.target as HTMLSelectElement).value);
    this.config.update((config) => ({ ...config, botLevel: level }));
  }

  protected setTimeControl(timeControl: TimeControl): void {
    this.config.update((config) => ({
      ...config,
      timeControl,
      increment: timeControl === 'untimed' ? 0 : config.increment,
    }));
  }

  protected setIncrement(event: Event): void {
    const increment = Number((event.target as HTMLSelectElement).value);
    this.config.update((config) => ({ ...config, increment }));
  }

  protected startMatch(): void {
    const config = this.config();
    void this.router.navigate(['/play'], {
      queryParams: {
        color: config.color,
        level: config.botLevel,
        time: config.timeControl,
        inc: config.timeControl === 'untimed' ? 0 : config.increment,
        autostart: 1,
      },
    });
  }

  protected skill(level: number): number {
    return (level - 1) * 2;
  }

  protected movetime(level: number): number {
    return 200 + level * 150;
  }

  protected nextRankKey(data: MeResponse): string {
    return data.rank_names[data.rank.tier] ?? '';
  }

  protected progressLabel(data: MeResponse): string {
    if (data.rank.maxed) {
      return this.translate.instant('dashboard.maxed');
    }
    if (data.rank.is_max_rank) {
      return this.translate.instant('dashboard.pointsToMax', { points: data.rank.points_to_next });
    }
    return this.translate.instant('dashboard.pointsToNext', { points: data.rank.points_to_next });
  }

  protected pointsText(delta: number): string {
    return delta > 0 ? `+${delta}` : '0';
  }

  protected percent(value: number): string {
    return this.translate.formatNumber(Math.round(value));
  }

  protected colorKey(color: string): string {
    return `common.${color}`;
  }

  protected resultClass(result: string): string {
    return `result-pill result-${result}`;
  }

  protected formatDate(value: string): string {
    return this.translate.formatDate(value);
  }
}
