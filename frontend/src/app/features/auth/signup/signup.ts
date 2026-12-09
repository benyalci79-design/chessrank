import { Component, computed, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { Router, RouterLink } from '@angular/router';
import { TranslatePipe } from '../../../core/i18n/translate.pipe';
import { TranslateService } from '../../../core/i18n/translate.service';
import { ApiService } from '../../../core/services/api.service';
import { AuthService } from '../../../core/services/auth.service';
import { RankBadgeComponent } from '../../../core/components/rank-badge/rank-badge';

@Component({
  selector: 'app-signup',
  standalone: true,
  imports: [FormsModule, RouterLink, TranslatePipe, RankBadgeComponent],
  templateUrl: './signup.html',
  styleUrl: '../login/login.css',
})
export class SignupComponent {
  private readonly auth = inject(AuthService);
  private readonly router = inject(Router);
  protected readonly translate = inject(TranslateService);

  protected readonly username = signal('');
  protected readonly email = signal('');
  protected readonly password = signal('');
  protected readonly confirmPassword = signal('');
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

    const username = this.username().trim();
    const email = this.email().trim();
    const password = this.password();
    const confirmPassword = this.confirmPassword();

    if (username === '' || email === '' || password === '' || confirmPassword === '') {
      this.formError.set('auth.validation.required');
      return;
    }
    if (!/^[A-Za-z0-9_]{3,24}$/.test(username)) {
      this.formError.set('auth.validation.invalidUsername');
      return;
    }
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
      this.formError.set('auth.validation.invalidEmail');
      return;
    }
    if (password.length < 8 || password.length > 72) {
      this.formError.set('auth.validation.passwordLength');
      return;
    }
    if (password !== confirmPassword) {
      this.formError.set('auth.validation.passwordMismatch');
      return;
    }

    this.loading.set(true);
    try {
      await this.auth.signup(username, email, password);
      await this.router.navigateByUrl('/dashboard');
    } catch (error) {
      this.errorCode.set(ApiService.errorCode(error));
    } finally {
      this.loading.set(false);
    }
  }
}
