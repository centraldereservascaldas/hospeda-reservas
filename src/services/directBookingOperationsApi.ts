import {
  isRecord,
  isDirectBookingOperationsOrder,
  isDirectBookingOperationsWebhook,
} from '../utils/apiValidation';
import type { DirectBookingOrderSummary } from './checkoutApi';
import { apiFetch } from './apiFetch';

export interface DirectBookingOperationsOrder {
  id: string;
  publicReference: string;
  status: DirectBookingOrderSummary['status'];
  listingId: string;
  from: string;
  to: string;
  guestName: string;
  guestEmail: string;
  quoteTotal: string;
  currency: 'BRL';
  paymentStatus: string | null;
  paymentMethod: string | null;
  gatewayPaymentId: string | null;
  staysReservationId: string | null;
  hasResumeToken?: boolean;
  resumeTokenExpiresAt?: string | null;
  resumeTokenRevocation?: {
    reviewedBy: string | null;
    at: string | null;
  } | null;
  existingDepositReviewRequired?: boolean;
  paymentApprovedWithoutConfirmedReservation: boolean;
  latePaymentAfterHold: boolean;
  staysActionFailed: boolean;
  confirmationEmail: {
    status: 'pending' | 'queued' | 'processing' | 'sent' | 'failed' | 'skipped';
    attempts: number;
    lastAttemptAt: string | null;
    queuedAt: string | null;
    nextAttemptAt: string | null;
    sentAt: string | null;
  } | null;
  staysCancellationConfirmed: boolean;
  gatewayRefundConfirmed: boolean;
  manualCancellationReview: {
    reason: string | null;
    reviewedBy: string | null;
    at: string | null;
  } | null;
  manualGatewayRefundReview: {
    reviewedBy: string | null;
    at: string | null;
  } | null;
  createdAt: string | null;
  updatedAt: string | null;
  lastEvent: {
    event?: string;
    status?: string;
    source?: string;
    code?: string;
    at?: string;
    previous_gateway_status?: string;
    gateway_status?: string;
    gateway_updated_at?: string;
  } | null;
  issue: {
    source: 'stays' | 'payment' | 'webhook' | string;
    action: string | null;
    status: string;
    code: string | null;
    message: string | null;
  } | null;
}

export interface DirectBookingOperationsPage {
  orders: DirectBookingOperationsOrder[];
  unmatchedWebhooks: DirectBookingOperationsWebhook[];
  unmatchedWebhookTotal: number;
  unmatchedWebhookCurrentPage: number;
  unmatchedWebhookLastPage: number;
  currentPage: number;
  lastPage: number;
  total: number;
}

export interface DirectBookingOperationsWebhook {
  id: string;
  gatewayPaymentId: string;
  status: 'received' | 'retrying' | 'failed' | 'queued' | 'processing';
  errorCode: string | null;
  attempts: number;
  canRetry: boolean;
  receivedAt: string | null;
  updatedAt: string | null;
}
class DirectBookingOperationsApiService {
  public async getDirectBookingOperationsOrders(
    page = 1,
    webhookPage = 1,
  ): Promise<DirectBookingOperationsPage> {
    const params = new URLSearchParams({ page: String(page), webhookPage: String(webhookPage) });
    const res = await apiFetch(`/api/owner/admin/direct-booking-orders?${params}`, {});
    const json: unknown = await res.json();
    if (!res.ok || !isRecord(json) || json.success !== true) {
      throw new Error(
        isRecord(json) && typeof json.message === 'string'
          ? json.message
          : 'Não foi possível carregar os pedidos em conferência.',
      );
    }
    if (
      !Array.isArray(json.orders) ||
      !json.orders.every(isDirectBookingOperationsOrder) ||
      !Array.isArray(json.unmatchedWebhooks) ||
      !json.unmatchedWebhooks.every(isDirectBookingOperationsWebhook) ||
      !Number.isInteger(json.unmatchedWebhookTotal) ||
      (json.unmatchedWebhookTotal as number) < json.unmatchedWebhooks.length ||
      !Number.isInteger(json.unmatchedWebhookCurrentPage) ||
      (json.unmatchedWebhookCurrentPage as number) < 1 ||
      !Number.isInteger(json.unmatchedWebhookLastPage) ||
      (json.unmatchedWebhookLastPage as number) < 1 ||
      !Number.isInteger(json.currentPage) ||
      (json.currentPage as number) < 1 ||
      !Number.isInteger(json.lastPage) ||
      (json.lastPage as number) < 0 ||
      !Number.isInteger(json.total) ||
      (json.total as number) < 0
    ) {
      throw new Error('A API retornou dados inválidos para os pedidos em conferência.');
    }
    return {
      orders: json.orders,
      unmatchedWebhooks: json.unmatchedWebhooks,
      unmatchedWebhookTotal: json.unmatchedWebhookTotal as number,
      unmatchedWebhookCurrentPage: json.unmatchedWebhookCurrentPage as number,
      unmatchedWebhookLastPage: json.unmatchedWebhookLastPage as number,
      currentPage: json.currentPage as number,
      lastPage: json.lastPage as number,
      total: json.total as number,
    };
  }

  public async retryDirectBookingWebhook(webhookId: string): Promise<void> {
    const res = await apiFetch(
      `/api/owner/admin/direct-booking-webhooks/${encodeURIComponent(webhookId)}/retry`,
      {
        method: 'POST',
      },
    );
    const json: unknown = await res.json();
    if (!res.ok || !isRecord(json) || json.success !== true || json.status !== 'queued') {
      throw new Error(
        isRecord(json) && typeof json.message === 'string'
          ? json.message
          : 'Não foi possível reenviar a notificação para conciliação.',
      );
    }
  }

  public async startManualDirectBookingCancellation(publicReference: string): Promise<void> {
    if (!/^[A-Za-z0-9]{40}$/.test(publicReference)) {
      throw new Error('Referência do pedido inválida.');
    }

    const res = await apiFetch(
      `/api/owner/admin/direct-booking-orders/${encodeURIComponent(publicReference)}/start-manual-cancellation`,
      {
        method: 'POST',
        cache: 'no-store',
      },
    );
    const json: unknown = await res.json();
    if (
      !res.ok ||
      !isRecord(json) ||
      json.success !== true ||
      json.status !== 'reembolso_pendente' ||
      !Array.isArray(json.requiredActions) ||
      !json.requiredActions.includes('stays_cancellation') ||
      !json.requiredActions.includes('gateway_refund')
    ) {
      throw new Error(
        isRecord(json) && typeof json.message === 'string'
          ? json.message
          : 'Não foi possível registrar o encaminhamento manual.',
      );
    }
  }

  public async verifyManualDirectBookingStaysCancellation(publicReference: string): Promise<void> {
    if (!/^[A-Za-z0-9]{40}$/.test(publicReference)) {
      throw new Error('Referência do pedido inválida.');
    }

    const res = await apiFetch(
      `/api/owner/admin/direct-booking-orders/${encodeURIComponent(publicReference)}/verify-manual-stays-cancellation`,
      {
        method: 'POST',
        cache: 'no-store',
      },
    );
    const json: unknown = await res.json();
    if (
      !res.ok ||
      !isRecord(json) ||
      json.success !== true ||
      json.staysCancellationConfirmed !== true ||
      typeof json.gatewayRefundConfirmed !== 'boolean'
    ) {
      throw new Error(
        isRecord(json) && typeof json.message === 'string'
          ? json.message
          : 'Não foi possível confirmar o cancelamento na Stays.',
      );
    }
  }

  public async verifyManualDirectBookingGatewayRefund(publicReference: string): Promise<void> {
    if (!/^[A-Za-z0-9]{40}$/.test(publicReference)) {
      throw new Error('Referência do pedido inválida.');
    }

    const res = await apiFetch(
      `/api/owner/admin/direct-booking-orders/${encodeURIComponent(publicReference)}/verify-manual-gateway-refund`,
      {
        method: 'POST',
        cache: 'no-store',
      },
    );
    const json: unknown = await res.json();
    if (
      !res.ok ||
      !isRecord(json) ||
      json.success !== true ||
      json.gatewayRefundConfirmed !== true
    ) {
      throw new Error(
        isRecord(json) && typeof json.message === 'string'
          ? json.message
          : 'Não foi possível confirmar o estorno no Mercado Pago.',
      );
    }
  }

  public async revokeDirectBookingResumeToken(publicReference: string): Promise<void> {
    if (!/^[A-Za-z0-9]{40}$/.test(publicReference)) {
      throw new Error('Referência do pedido inválida.');
    }

    const res = await apiFetch(
      `/api/owner/admin/direct-booking-orders/${encodeURIComponent(publicReference)}/revoke-resume-token`,
      {
        method: 'POST',
        cache: 'no-store',
      },
    );
    const json: unknown = await res.json();
    if (
      !res.ok ||
      !isRecord(json) ||
      json.success !== true ||
      (json.status !== 'revoked' && json.status !== 'already_revoked')
    ) {
      throw new Error(
        isRecord(json) && typeof json.message === 'string'
          ? json.message
          : 'Não foi possível revogar a credencial de retomada.',
      );
    }
  }
}

export const directBookingOperationsApi = new DirectBookingOperationsApiService();
