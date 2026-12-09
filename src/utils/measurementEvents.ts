import type { DirectBookingOrderSummary } from '../services/checkoutApi';
import { readMeasurementConsent } from './measurementConsent';
import { recordSiteMetric } from './siteMeasurement';

type FunnelEvent =
  | { event: 'search'; has_dates: boolean; guests: number; children?: number; infants?: number; pets?: number; results_count?: number }
  | { event: 'view_item'; items: [{ item_id: string }]; item_name?: string; item_category?: string }
  | { event: 'view_item_list'; items: Array<{ item_id: string }>; item_list_name?: string }
  | { event: 'select_item'; items: [{ item_id: string }]; item_list_name?: string; index?: number }
  | { event: 'begin_checkout'; items: [{ item_id: string }]; checkout_type: 'new_booking' | 'existing_reservation'; nights?: number; guests?: number; pets?: number }
  | { event: 'resume_checkout'; checkout_type: 'existing_reservation'; payment_due?: boolean }
  | { event: 'add_payment_info'; payment_type: 'pix' | 'card'; checkout_type?: 'new_booking' | 'existing_reservation' }
  | { event: 'payment_pending' | 'payment_failed'; payment_type?: 'pix' | 'card'; checkout_type: 'new_booking' | 'existing_reservation'; error_category?: string }
  | {
      event: 'purchase';
      transaction_id: string;
      currency: 'BRL';
      value: number;
      items: [{ item_id: string }];
      checkout_type: 'new_booking' | 'existing_reservation';
    };

const emittedPurchases = new Set<string>();
const pendingPurchases = new Set<string>();
const PURCHASE_STORAGE_PREFIX = 'crcn.purchaseEmitted.v1.';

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
  if ('guests' in event && event.guests !== undefined && (!Number.isInteger(event.guests) || event.guests < (event.event === 'search' ? 1 : 0) || event.guests > 30)) return false;
  if ('children' in event && event.children !== undefined && (!Number.isInteger(event.children) || event.children < 0 || event.children > 30)) return false;
  if ('infants' in event && event.infants !== undefined && (!Number.isInteger(event.infants) || event.infants < 0 || event.infants > 30)) return false;
  if ('pets' in event && event.pets !== undefined && (!Number.isInteger(event.pets) || event.pets < 0 || event.pets > 10)) return false;
  if ('results_count' in event && event.results_count !== undefined && (!Number.isInteger(event.results_count) || event.results_count < 0)) return false;
  if ('nights' in event && event.nights !== undefined && (!Number.isInteger(event.nights) || event.nights < 1 || event.nights > 60)) return false;
  if ('index' in event && event.index !== undefined && (!Number.isInteger(event.index) || event.index < 0)) return false;
  if (event.event === 'view_item') recordSiteMetric('view_item', event.items[0].item_id);
  if (event.event === 'begin_checkout' && event.checkout_type === 'new_booking') {
    recordSiteMetric('reserve_click', event.items[0].item_id);
  }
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
  checkoutType: 'new_booking' | 'existing_reservation' = order.origin === 'stays_existing' ? 'existing_reservation' : 'new_booking',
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
  const key = `${PURCHASE_STORAGE_PREFIX}${order.publicReference}`;
  if (emittedPurchases.has(key) || pendingPurchases.has(key)) return false;
  try {
    if (window.localStorage.getItem(key) === '1') return false;
  } catch {
    // The in-memory set still prevents repeat emission in this page.
  }

  pendingPurchases.add(key);
  try {
    if (!globalThis.crypto?.subtle) return false;
    const digest = await globalThis.crypto.subtle.digest(
      'SHA-256',
      new TextEncoder().encode(`crcn-purchase-v1:${order.publicReference}`),
    );
    const transactionId = `crcn_${Array.from(new Uint8Array(digest), (byte) => byte.toString(16).padStart(2, '0')).join('')}`;
    const emitted = emitFunnelEvent({
      event: 'purchase',
      transaction_id: transactionId,
      currency: 'BRL',
      value,
      items: [{ item_id: order.listingId }],
      checkout_type: checkoutType,
    });
    if (!emitted) return false;
    emittedPurchases.add(key);
    try {
      window.localStorage.setItem(key, '1');
    } catch {
      // The event was emitted and is still deduplicated for this page.
    }
    return true;
  } catch {
    return false;
  } finally {
    pendingPurchases.delete(key);
  }
}
