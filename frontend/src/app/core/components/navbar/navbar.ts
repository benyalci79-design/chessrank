import { Component, inject } from '@angular/core';
import { Router, RouterLink, RouterLinkActive } from '@angular/router';
import { TranslatePipe } from '../../i18n/translate.pipe';
import { TranslateService } from '../../i18n/translate.service';
import { AuthService } from '../../services/auth.service';
import { RankBadgeComponent } from '../rank-badge/rank-badge';

@Component({
  selector: 'app-navbar',
  standalone: true,
  imports: [RouterLink, RouterLinkActive, TranslatePipe, RankBadgeComponent],
  templateUrl: './navbar.html',
  styleUrl: './navbar.css',
})
export class NavbarComponent {
  protected readonly auth = inject(AuthService);
  protected readonly translate = inject(TranslateService);
  private readonly router = inject(Router);

  protected setLanguage(event: Event): void {
    const value = (event.target as HTMLSelectElement).value as 'en' | 'tr' | 'es';
    void this.translate.setLanguage(value);
  }

  protected logout(): void {
    this.auth.logout();
    void this.router.navigateByUrl('/login');
  }

  protected initial(): string {
    const username = this.auth.user()?.username;
    return username === undefined || username === '' ? '?' : username.charAt(0).toUpperCase();
  }
}
