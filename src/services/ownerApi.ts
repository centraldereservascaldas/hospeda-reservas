import {
  isFiniteNumber,
  isOwnerAccessRequest,
  isOwnerAccessStatus,
  isRecord,
  isStaysOwnerSummary,
} from '../utils/apiValidation';
import { isOwnerDashboardData } from '../utils/ownerDashboardValidation';
import { isSafeMediaUrl } from '../utils/propertyMedia';
import { apiFetch } from './apiFetch';

export type OwnerAccessStatus = 'none' | 'pending' | 'approved' | 'suspended' | 'rejected';

export interface OwnerAccessRequest {
  userId: string;
  fullName: string;
  email: string;
  requestedAt: string;
}

export interface StaysOwnerSummary {
  id: string;
  name: string;
  propertyCount?: number;
}

export interface OwnerDashboardData {
  period: { from: string; to: string };
  ownerName: string;
  totals: { debit: number; credit: number };
  properties: Array<{
    staysListingId: string;
    title: string;
    image: string;
    debit: number;
    credit: number;
  }>;
  reservations: Array<{
    id: string;
    code: string;
    listingId: string;
    propertyTitle: string;
    propertyImage: string;
    guestName: string;
    checkIn: string;
    checkOut: string;
    status: 'confirmed' | 'cancelled' | 'blocked' | 'other';
    paymentStatus: 'paid' | 'partial' | 'unpaid' | 'unknown';
    total: number;
    currency: string;
    nights: number;
  }>;
  entries: Array<{
    id: string;
    date: string;
    listingId: string;
    propertyTitle: string;
    reservationId: string | null;
    reservationCode: string | null;
    description: string;
    publicNote: string | null;
    type: 'debit' | 'credit';
    status: string;
    amount: number;
  }>;
}

export interface OwnerAccountingDetails {
  reservationCode: string;
  guestName: string;
  checkIn: string;
  checkOut: string;
  nights: number;
  fees: Array<{ label: string; amount: number }>;
  payout: number;
  ledgerEntry: {
    date: string;
    type: 'debit' | 'credit';
    status: string;
    description: string;
    amount: number;
  };
}

class OwnerApiService {
  public async getOwnerAccess(): Promise<OwnerAccessStatus> {
    const res = await apiFetch('/api/owner/access', {});
    const json: unknown = await res.json();
    if (!res.ok || !isRecord(json) || json.success !== true) {
      throw new Error(
        isRecord(json) && typeof json.message === 'string'
          ? json.message
          : 'Não foi possível verificar o acesso de proprietário.',
      );
    }
    if (!isOwnerAccessStatus(json.status))
      throw new Error('A API retornou um status inválido de acesso de proprietário.');
    return json.status;
  }

  public async requestOwnerAccess(): Promise<OwnerAccessStatus> {
    const res = await apiFetch('/api/owner/access/request', {
      method: 'POST',
    });
    const json: unknown = await res.json();
    if (!res.ok || !isRecord(json) || json.success !== true) {
      throw new Error(
        isRecord(json) && typeof json.message === 'string'
          ? json.message
          : 'Não foi possível solicitar acesso ao painel.',
      );
    }
    if (!isOwnerAccessStatus(json.status))
      throw new Error('A API retornou um status inválido de acesso de proprietário.');
    return json.status;
  }

  public async getOwnerDashboard(from: string, to: string): Promise<OwnerDashboardData> {
    const query = new URLSearchParams({ from, to });
    const res = await apiFetch(`/api/owner/dashboard?${query}`, {});
    const json: unknown = await res.json();
    if (!res.ok || !isRecord(json) || json.success !== true) {
      throw new Error(
        isRecord(json) && typeof json.message === 'string'
          ? json.message
          : 'Não foi possível carregar o painel de proprietário.',
      );
    }
    if (!isOwnerDashboardData(json)) {
      throw new Error('A API retornou dados inválidos para o painel de proprietário.');
    }
    return {
      ...json,
      properties: json.properties.map((property) => ({
        ...property,
        image: isSafeMediaUrl(property.image) ? property.image : '',
      })),
      reservations: json.reservations.map((reservation) => ({
        ...reservation,
        propertyImage: isSafeMediaUrl(reservation.propertyImage) ? reservation.propertyImage : '',
      })),
    };
  }

  public async getOwnerAccountingDetails(
    entryId: string,
    listingId: string,
    from: string,
    to: string,
  ): Promise<OwnerAccountingDetails> {
    const query = new URLSearchParams({ listingId, from, to });
    const res = await fetch(
      `/api/owner/accounting/entries/${encodeURIComponent(entryId)}/details?${query}`,
      {},
    );
    const json: unknown = await res.json();
    if (!res.ok || !isRecord(json) || json.success !== true || !isRecord(json.details)) {
      throw new Error(
        isRecord(json) && typeof json.message === 'string'
          ? json.message
          : 'Não foi possível carregar os detalhes do lançamento.',
      );
    }
    const detail = json.details;
    const isFee = (value: unknown): value is OwnerAccountingDetails['fees'][number] =>
      isRecord(value) && typeof value.label === 'string' && isFiniteNumber(value.amount);
    const isLedgerEntry = (value: unknown): value is OwnerAccountingDetails['ledgerEntry'] =>
      isRecord(value) &&
      typeof value.date === 'string' &&
      (value.type === 'debit' || value.type === 'credit') &&
      typeof value.status === 'string' &&
      typeof value.description === 'string' &&
      isFiniteNumber(value.amount);
    if (
      typeof detail.reservationCode !== 'string' ||
      typeof detail.guestName !== 'string' ||
      typeof detail.checkIn !== 'string' ||
      typeof detail.checkOut !== 'string' ||
      !isFiniteNumber(detail.nights) ||
      !Array.isArray(detail.fees) ||
      !detail.fees.every(isFee) ||
      !isFiniteNumber(detail.payout) ||
      !isLedgerEntry(detail.ledgerEntry)
    ) {
      throw new Error('A API retornou detalhes financeiros inválidos.');
    }
    return detail as unknown as OwnerAccountingDetails;
  }

  public async createOwnerCalendarBlock(input: {
    listingId: string;
    from: string;
    to: string;
    reason?: string;
  }): Promise<void> {
    const res = await fetch('/api/owner/calendar/blocks', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(input),
    });
    const json: unknown = await res.json();
    if (!res.ok || !isRecord(json) || json.success !== true || json.status !== 'blocked') {
      throw new Error(
        isRecord(json) && typeof json.message === 'string'
          ? json.message
          : 'Não foi possível bloquear essas datas.',
      );
    }
  }

  public async getOwnerAdminStatus(): Promise<{
    isAdmin: boolean;
    canManagePayments: boolean;
  }> {
    const res = await apiFetch('/api/owner/admin/status', {});
    const json: unknown = await res.json();
    if (
      !res.ok ||
      !isRecord(json) ||
      json.success !== true ||
      typeof json.isAdmin !== 'boolean' ||
      typeof json.canManagePayments !== 'boolean'
    ) {
      throw new Error(
        isRecord(json) && typeof json.message === 'string'
          ? json.message
          : 'Não foi possível verificar o acesso administrativo.',
      );
    }
    return { isAdmin: json.isAdmin, canManagePayments: json.canManagePayments };
  }

  public async getOwnerAccessRequests(): Promise<OwnerAccessRequest[]> {
    const res = await apiFetch('/api/owner/admin/requests', {});
    const json: unknown = await res.json();
    if (!res.ok || !isRecord(json) || json.success !== true) {
      throw new Error(
        isRecord(json) && typeof json.message === 'string'
          ? json.message
          : 'Não foi possível carregar as solicitações.',
      );
    }
    if (!Array.isArray(json.requests) || !json.requests.every(isOwnerAccessRequest)) {
      throw new Error('A API retornou dados inválidos para as solicitações.');
    }
    return json.requests;
  }

  public async searchStaysOwners(query: string): Promise<StaysOwnerSummary[]> {
    const params = new URLSearchParams({ q: query });
    const res = await apiFetch(`/api/owner/admin/stays-owners?${params}`, {});
    const json: unknown = await res.json();
    if (!res.ok || !isRecord(json) || json.success !== true) {
      throw new Error(
        isRecord(json) && typeof json.message === 'string'
          ? json.message
          : 'Não foi possível pesquisar os proprietários na Stays.',
      );
    }
    if (!Array.isArray(json.owners) || !json.owners.every(isStaysOwnerSummary)) {
      throw new Error('A API retornou dados inválidos para os proprietários da Stays.');
    }
    return json.owners;
  }

  public async approveOwnerAccess(userId: string, staysOwnerId: string): Promise<void> {
    const res = await apiFetch('/api/owner/admin/approve', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ userId, staysOwnerId, identityVerified: true }),
    });
    const json: unknown = await res.json();
    if (!res.ok || !isRecord(json) || json.success !== true || json.status !== 'approved') {
      throw new Error(
        isRecord(json) && typeof json.message === 'string'
          ? json.message
          : 'Não foi possível aprovar o acesso.',
      );
    }
  }

  public async rejectOwnerAccess(userId: string): Promise<void> {
    const res = await apiFetch('/api/owner/admin/reject', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ userId }),
    });
    const json: unknown = await res.json();
    if (!res.ok || !isRecord(json) || json.success !== true || json.status !== 'rejected') {
      throw new Error(
        isRecord(json) && typeof json.message === 'string'
          ? json.message
          : 'Não foi possível recusar o acesso.',
      );
    }
  }
}

export const ownerApi = new OwnerApiService();
