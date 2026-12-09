import { HttpErrorResponse, HttpInterceptorFn } from '@angular/common/http';
import { Injector, inject } from '@angular/core';
import { catchError, throwError } from 'rxjs';
import { AuthService } from '../services/auth.service';

export const authInterceptor: HttpInterceptorFn = (request, next) => {
  const auth = inject(AuthService);
  const injector = inject(Injector);
  const token = auth.token();

  const authenticatedRequest =
    token === null ? request : request.clone({ setHeaders: { Authorization: `Bearer ${token}` } });

  return next(authenticatedRequest).pipe(
    catchError((error: unknown) => {
      if (error instanceof HttpErrorResponse && error.status === 401 && token !== null) {
        const isAuthEndpoint = request.url.includes('/auth/');
        if (!isAuthEndpoint) {
          injector.get(AuthService).handleUnauthorized();
        }
      }
      return throwError(() => error);
    }),
  );
};
