import type {
  CheckoutPaymentAttemptSummary,
  DirectBookingOrderSummary,
} from '../services/checkoutApi';
import { readMeasurementConsent } from './measurementConsent';
import { isSensitiveCheckoutPath } from './checkoutUrl';

type FunnelEvent =
  | {
      event: 'search';
      has_dates: boolean;
      guests: number;
      children?: number;
      infants?: number;
      pets?: number;
    }
  | { event: 'view_item'; items: [{ item_id: string }] }
  | { event: 'view_item_list'; items: Array<{ item_id: string }> }
  | { event: 'select_item'; items: [{ item_id: string }]; item_list_name: string; index?: number }
  | {
      event: 'begin_checkout';
      items: [{ item_id: string }];
      checkout_type: 'new_booking';
      nights: number;
      guests: number;
      pets: number;
    }
  | {
      event: 'add_payment_info';
      payment_type: 'pix' | 'card';
      checkout_type: 'new_booking' | 'existing_reservation';
    }
  | {
      event: 'existing_reservation_payment';
      payment_type: 'pix' | 'card';
      value: number;
      currency: 'BRL';
      transaction_id: string;
    }
  | {
      event: 'checkout_payment_status';
      checkout_type: 'new_booking' | 'existing_reservation';
      payment_type: 'pix' | 'card';
      payment_attempt_status: CheckoutPaymentAttemptSummary['status'];
    }
  | {
      event: 'purchase';
      transaction_id: string;
      currency: 'BRL';
      value: number;
      items: [{ item_id: string }];
    };

const emittedPurchases = new Set<string>();
const pendingPurchases = new Set<string>();
const PURCHASE_STORAGE_PREFIX = 'crcn.purchaseEmitted.v2.';
const PAYMENT_STATUS_STORAGE_PREFIX = 'crcn.paymentStatusEmitted.v1.';
const emittedPaymentStatuses = new Set<string>();

export function emitFunnelEvent(event: FunnelEvent): boolean {
  if ('items' in event && event.items.some((item) => !/^[A-Za-z0-9_-]+$/.test(item.item_id))) {
    return false;
  }
  if (event.event === 'view_item_list' && event.items.length === 0) return false;
  if (
    event.event === 'search' &&
    (!Number.isInteger(event.guests) || event.guests < 1 || event.guests > 30)
  )
    return false;
  if (
    'nights' in event &&
    (!Number.isInteger(event.nights) || event.nights < 1 || event.nights > 60)
  )
    return false;
  if (
    'index' in event &&
    event.index !== undefined &&
    (!Number.isInteger(event.index) || event.index < 0)
  )
    return false;
  if ('value' in event && (!Number.isFinite(event.value) || event.value <= 0)) return false;
  if (isSensitiveCheckoutPath(window.location.pathname)) return false;
  const consent = readMeasurementConsent();
  if (!consent?.analytics || !consent.advertising) return false;
  if (!document.getElementById('crcn-gtm-script')) return false;
  const dataLayer = (window as Window & { dataLayer?: unknown[] }).dataLayer;
  if (!dataLayer) return false;
  dataLayer.push(event);
  return true;
}

export function emitViewItemList(itemIds: string[]): boolean {
  if (itemIds.length === 0 || itemIds.some((itemId) => !/^[A-Za-z0-9_-]+$/.test(itemId))) {
    return false;
  }

  return emitFunnelEvent({
    event: 'view_item_list',
    items: itemIds.map((itemId) => ({ item_id: itemId })),
  });
}

export async function emitConfirmedPurchase(
  order: DirectBookingOrderSummary,
  paymentMethod?: 'pix' | 'card',
): Promise<boolean> {
  if (
    !['confirmado', 'concluido'].includes(order.status) ||
    !order.reservationConfirmed ||
    order.paymentStatus !== 'approved' ||
    order.currency !== 'BRL' ||
    !/^[A-Za-z0-9]{40}$/.test(order.publicReference) ||
    !/^[A-Za-z0-9_-]+$/.test(order.listingId) ||
    !/^\d+(?:\.\d{1,2})?$/.test(order.quoteTotal)
  ) {
    return false;
  }

  const value = Number(order.quoteTotal);
  if (!Number.isFinite(value) || value <= 0) return false;
  if (!globalThis.crypto?.subtle) return false;
  try {
    const digest = await globalThis.crypto.subtle.digest(
      'SHA-256',
      new TextEncoder().encode(`crcn-purchase-v1:${order.publicReference}`),
    );
    const transactionId = `crcn_${Array.from(new Uint8Array(digest), (byte) =>
      byte.toString(16).padStart(2, '0'),
    ).join('')}`;
    const key = `${PURCHASE_STORAGE_PREFIX}${transactionId}`;
    if (emittedPurchases.has(key) || pendingPurchases.has(key)) return false;
    try {
      if (window.localStorage.getItem(key) === '1') return false;
    } catch {
      // The in-memory set still prevents repeat emission in this page.
    }

    const isExistingReservation = order.origin === 'stays_existing';
    if (isExistingReservation && !paymentMethod) return false;
    pendingPurchases.add(key);
    try {
      const purchaseEvent: FunnelEvent | null = isExistingReservation
        ? paymentMethod
          ? {
              event: 'existing_reservation_payment',
              payment_type: paymentMethod,
              value,
              currency: 'BRL',
              transaction_id: transactionId,
            }
          : null
        : {
            event: 'purchase',
            transaction_id: transactionId,
            currency: 'BRL',
            value,
            items: [{ item_id: order.listingId }],
          };
      if (!purchaseEvent) return false;
      const emitted = emitFunnelEvent(purchaseEvent);
      if (!emitted) return false;
      emittedPurchases.add(key);
      try {
        window.localStorage.setItem(key, '1');
      } catch {
        // The event was emitted and is still deduplicated for this page.
      }
      return true;
    } finally {
      pendingPurchases.delete(key);
    }
  } catch {
    return false;
  }
}

export async function emitPaymentAttemptStatus(
  order: DirectBookingOrderSummary,
  attempt: CheckoutPaymentAttemptSummary,
): Promise<boolean> {
  if (!/^[A-Za-z0-9]{40}$/.test(order.publicReference)) return false;
  const fingerprint = [
    order.publicReference,
    attempt.status,
    attempt.method,
    attempt.expiresAt ?? attempt.paidAt ?? attempt.amount,
  ].join(':');
  if (!globalThis.crypto?.subtle) return false;

  try {
    const digest = await globalThis.crypto.subtle.digest(
      'SHA-256',
      new TextEncoder().encode(`crcn-payment-status-v1:${fingerprint}`),
    );
    const key = `${PAYMENT_STATUS_STORAGE_PREFIX}${Array.from(new Uint8Array(digest), (byte) =>
      byte.toString(16).padStart(2, '0'),
    ).join('')}`;
    if (emittedPaymentStatuses.has(key)) return false;
    try {
      if (window.localStorage.getItem(key) === '1') return false;
    } catch {
      // The in-memory set still prevents duplicate events in this page.
    }

    const emitted = emitFunnelEvent({
      event: 'checkout_payment_status',
      checkout_type: order.origin === 'stays_existing' ? 'existing_reservation' : 'new_booking',
      payment_type: attempt.method,
      payment_attempt_status: attempt.status,
    });
    if (!emitted) return false;

    emittedPaymentStatuses.add(key);
    try {
      window.localStorage.setItem(key, '1');
    } catch {
      // The event was emitted and remains deduplicated in memory for this page.
    }
    return true;
  } catch {
    return false;
  }
}
