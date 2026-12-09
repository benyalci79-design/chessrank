import { HttpClient, HttpErrorResponse, HttpParams } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable } from 'rxjs';
import {
  AuthResponse,
  MatchResponse,
  MatchSubmission,
  MatchesResponse,
  MeResponse,
} from '../models';

@Injectable({ providedIn: 'root' })
export class ApiService {
  private readonly http = inject(HttpClient);
  private readonly baseUrl = '/api';

  signup(username: string, email: string, password: string): Observable<AuthResponse> {
    return this.http.post<AuthResponse>(`${this.baseUrl}/auth/signup`, {
      username,
      email,
      password,
    });
  }

  login(email: string, password: string): Observable<AuthResponse> {
    return this.http.post<AuthResponse>(`${this.baseUrl}/auth/login`, { email, password });
  }

  me(): Observable<MeResponse> {
    return this.http.get<MeResponse>(`${this.baseUrl}/me`);
  }

  matches(limit = 10): Observable<MatchesResponse> {
    return this.http.get<MatchesResponse>(`${this.baseUrl}/matches`, {
      params: new HttpParams().set('limit', String(limit)),
    });
  }

  submitMatch(payload: MatchSubmission): Observable<MatchResponse> {
    return this.http.post<MatchResponse>(`${this.baseUrl}/matches`, payload);
  }

  static errorCode(error: unknown): string {
    if (error instanceof HttpErrorResponse) {
      if (error.status === 0) {
        return 'NETWORK_ERROR';
      }
      const code = error.error?.error?.code;
      return typeof code === 'string' && code !== '' ? code : 'UNKNOWN_ERROR';
    }
    return 'UNKNOWN_ERROR';
  }
}
