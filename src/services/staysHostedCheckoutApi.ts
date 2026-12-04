import { isRecord } from '../utils/apiValidation';
import { apiFetch } from './apiFetch';

export interface StaysCheckoutReadinessResponse {
  ready: boolean;
  code: string | null;
  message: string;
}

export type StaysCheckoutStartResponse =
  { success: true; checkoutUrl: string } | { success: false; code: string; message: string };

class StaysHostedCheckoutApiService {
  public async getStaysCheckoutReadiness(): Promise<StaysCheckoutReadinessResponse | null> {
    try {
      const response = await apiFetch('/api/stays-checkout/readiness', {
        cache: 'no-store',
        headers: { Accept: 'application/json' },
      });
      const json: unknown = await response.json();
      if (
        !response.ok ||
        !isRecord(json) ||
        typeof json.ready !== 'boolean' ||
        (json.code !== null && typeof json.code !== 'string') ||
        typeof json.message !== 'string'
      ) {
        return null;
      }
      return { ready: json.ready, code: json.code, message: json.message };
    } catch {
      return null;
    }
  }

  public async startStaysCheckout(payload: {
    listingId: string;
    from: string;
    to: string;
    guests: number;
    quoteTotal: number;
    guest: { fullName: string; email: string };
  }): Promise<StaysCheckoutStartResponse | null> {
    try {
      const response = await apiFetch('/api/stays-checkout', {
        method: 'POST',
        cache: 'no-store',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify(payload),
      });
      const json: unknown = await response.json();
      if (!isRecord(json) || typeof json.success !== 'boolean') return null;
      if (json.success === true) {
        return typeof json.checkoutUrl === 'string'
          ? { success: true, checkoutUrl: json.checkoutUrl }
          : null;
      }
      return typeof json.code === 'string' && typeof json.message === 'string'
        ? { success: false, code: json.code, message: json.message }
        : null;
    } catch {
      return null;
    }
  }
}

export const staysHostedCheckoutApi = new StaysHostedCheckoutApiService();
