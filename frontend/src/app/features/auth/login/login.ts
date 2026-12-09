import { Component, computed, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { Router, RouterLink } from '@angular/router';
import { TranslatePipe } from '../../../core/i18n/translate.pipe';
import { TranslateService } from '../../../core/i18n/translate.service';
import { ApiService } from '../../../core/services/api.service';
import { AuthService } from '../../../core/services/auth.service';
import { RankBadgeComponent } from '../../../core/components/rank-badge/rank-badge';

@Component({
  selector: 'app-login',
  standalone: true,
  imports: [FormsModule, RouterLink, TranslatePipe, RankBadgeComponent],
  templateUrl: './login.html',
  styleUrl: './login.css',
})
export class LoginComponent {
  private readonly auth = inject(AuthService);
  private readonly router = inject(Router);
  protected readonly translate = inject(TranslateService);

  protected readonly email = signal('');
  protected readonly password = signal('');
  protected readonly loading = signal(false);
  protected readonly formError = signal<string | null>(null);
  protected readonly errorCode = signal<string | null>(null);

  protected readonly errorMessage = computed(() => {
    const code = this.errorCode();
    return code === null ? '' : this.translate.errorText(code);
  });

  protected async submit(): Promise<void> {
    if (this.loading()) {
      return;
    }

    this.formError.set(null);
    this.errorCode.set(null);

    const email = this.email().trim();
    const password = this.password();

    if (email === '' || password === '') {
      this.formError.set('auth.validation.required');
      return;
    }
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
      this.formError.set('auth.validation.invalidEmail');
      return;
    }

    this.loading.set(true);
    try {
      await this.auth.login(email, password);
      await this.router.navigateByUrl('/dashboard');
    } catch (error) {
      this.errorCode.set(ApiService.errorCode(error));
    } finally {
      this.loading.set(false);
    }
  }
}
