import { Component, computed, input } from '@angular/core';

@Component({
  selector: 'app-rank-badge',
  standalone: true,
  template: `
    <div
      class="rank-badge"
      [class]="'rank-badge tier-' + tier() + ' size-' + size()"
      [attr.aria-label]="label() || null"
      role="img"
    >
      <span class="badge-inner" aria-hidden="true">
        <span class="badge-tier">{{ tier() }}</span>
        <span class="badge-stars">{{ stars() }}</span>
      </span>
    </div>
  `,
  styleUrl: './rank-badge.css',
})
export class RankBadgeComponent {
  readonly tier = input.required<number>();
  readonly size = input<'sm' | 'md' | 'lg'>('md');
  readonly label = input<string>('');

  protected readonly stars = computed(() => {
    const tier = this.tier();
    if (tier <= 3) {
      return '★';
    }
    if (tier <= 6) {
      return '★★';
    }
    if (tier <= 9) {
      return '★★★';
    }
    return '★★★★';
  });
}
