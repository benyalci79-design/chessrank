import { HttpErrorResponse } from '@angular/common/http';
import { ApiService } from './api.service';

describe('ApiService.errorCode', () => {
  it('returns a server error code', () => {
    const error = new HttpErrorResponse({
      status: 422,
      error: { error: { code: 'INVALID_PGN', message: 'Invalid PGN' } },
    });

    expect(ApiService.errorCode(error)).toBe('INVALID_PGN');
  });

  it('detects network failures', () => {
    const error = new HttpErrorResponse({ status: 0 });
    expect(ApiService.errorCode(error)).toBe('NETWORK_ERROR');
  });

  it('falls back for unknown errors', () => {
    expect(ApiService.errorCode(new Error('boom'))).toBe('UNKNOWN_ERROR');
  });
});
