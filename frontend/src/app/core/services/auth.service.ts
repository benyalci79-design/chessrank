import { HttpClient } from '@angular/common/http';
import { Injectable, computed, inject, signal } from '@angular/core';
import { Router } from '@angular/router';
import { firstValueFrom } from 'rxjs';
import { AuthResponse, User } from '../models';
import { ApiService } from './api.service';

const TOKEN_KEY = 'chessrank.token';

@Injectable({ providedIn: 'root' })
export class AuthService {
  private readonly http = inject(HttpClient);
  private readonly api = inject(ApiService);
  private readonly router = inject(Router);

  readonly token = signal<string | null>(localStorage.getItem(TOKEN_KEY));
  readonly user = signal<User | null>(null);
  readonly initialized = signal(false);
  readonly isAuthenticated = computed(() => this.token() !== null);

  async init(): Promise<void> {
    if (this.initialized()) {
      return;
    }

    const token = this.token();
    if (token !== null) {
      try {
        const me = await firstValueFrom(this.api.me());
        this.user.set(me.user);
      } catch {
        this.clearSession();
      }
    }

    this.initialized.set(true);
  }

  async login(email: string, password: string): Promise<void> {
    const response = await firstValueFrom(this.api.login(email, password));
    this.setSession(response);
  }

  async signup(username: string, email: string, password: string): Promise<void> {
    const response = await firstValueFrom(this.api.signup(username, email, password));
    this.setSession(response);
  }

  async refresh(): Promise<User> {
    const me = await firstValueFrom(this.api.me());
    this.user.set(me.user);
    return me.user;
  }

  setUser(user: User): void {
    this.user.set(user);
  }

  logout(): void {
    this.clearSession();
    void this.router.navigateByUrl('/login');
  }

  handleUnauthorized(): void {
    if (this.token() === null) {
      return;
    }
    this.clearSession();
    void this.router.navigateByUrl('/login');
  }

  private setSession(response: AuthResponse): void {
    localStorage.setItem(TOKEN_KEY, response.token);
    this.token.set(response.token);
    this.user.set(response.user);
    this.initialized.set(true);
  }

  private clearSession(): void {
    localStorage.removeItem(TOKEN_KEY);
    this.token.set(null);
    this.user.set(null);
  }
}
