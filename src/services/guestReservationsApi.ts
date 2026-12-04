import type { Reservation, ReservationCancellationResult } from '../types';
import {
  isDirectBookingCancellationReceipt,
  isDirectBookingOrderListItem,
  isRecord,
  isReservation,
} from '../utils/apiValidation';
import { isSafeMediaUrl } from '../utils/propertyMedia';
import type { DirectBookingCancellationReceipt, DirectBookingOrderListItem } from './checkoutApi';
import { apiFetch } from './apiFetch';

export class ReservationCancellationSupportRequiredError extends Error {}

class GuestReservationsApiService {
  public async syncStaysGuest(): Promise<{ success: boolean; message?: string } | null> {
    try {
      const res = await apiFetch('/api/auth/sync-stays', {
        method: 'POST',
      });
      if (!res.ok) return null;
      const json: unknown = await res.json();
      if (
        !isRecord(json) ||
        typeof json.success !== 'boolean' ||
        (json.message !== undefined && typeof json.message !== 'string') ||
        (json.success && json.staysSynced !== true)
      )
        return null;
      return {
        success: json.success,
        ...(typeof json.message === 'string' ? { message: json.message } : {}),
      };
    } catch (err) {
      console.warn('Error syncing authenticated guest:', err);
      return null;
    }
  }

  public async getMyReservations(): Promise<Reservation[]> {
    const res = await apiFetch('/api/my-reservations', {});
    const json: unknown = await res.json();
    if (!res.ok || !isRecord(json) || json.success !== true) {
      throw new Error(
        isRecord(json) && typeof json.message === 'string'
          ? json.message
          : 'Não foi possível carregar suas reservas.',
      );
    }
    if (!Array.isArray(json.data) || !json.data.every(isReservation)) {
      throw new Error('A API retornou dados inválidos para reservas.');
    }
    return json.data.map((reservation) => ({
      ...reservation,
      propertyImage: isSafeMediaUrl(reservation.propertyImage) ? reservation.propertyImage : '',
    }));
  }

  public async getMyDirectBookingOrders(): Promise<DirectBookingOrderListItem[]> {
    const res = await apiFetch('/api/my-direct-booking-orders', {
      cache: 'no-store',
    });
    const json: unknown = await res.json();
    if (!res.ok || !isRecord(json) || json.success !== true) {
      throw new Error(
        isRecord(json) && typeof json.message === 'string'
          ? json.message
          : 'Não foi possível carregar suas compras no site.',
      );
    }
    if (!Array.isArray(json.data) || !json.data.every(isDirectBookingOrderListItem)) {
      throw new Error('A API retornou dados inválidos para as compras no site.');
    }
    return json.data;
  }

  public async requestDirectBookingCancellation(publicReference: string): Promise<{
    cancellationReceipt: DirectBookingCancellationReceipt;
    alreadyRequested: boolean;
    message: string;
  }> {
    if (!/^[A-Za-z0-9]{40}$/.test(publicReference)) {
      throw new Error('Referência do pedido inválida.');
    }

    const res = await apiFetch(
      `/api/my-direct-booking-orders/${encodeURIComponent(publicReference)}/cancel`,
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
      json.cancellationStatus !== 'requested' ||
      typeof json.message !== 'string' ||
      typeof json.alreadyRequested !== 'boolean' ||
      !isDirectBookingCancellationReceipt(json.cancellationReceipt) ||
      json.cancellationReceipt.protocol !== `CANCEL-${publicReference}`
    ) {
      throw new Error(
        isRecord(json) && typeof json.message === 'string'
          ? json.message
          : 'Não foi possível registrar a solicitação de cancelamento.',
      );
    }

    return {
      cancellationReceipt: json.cancellationReceipt,
      alreadyRequested: json.alreadyRequested,
      message: json.message,
    };
  }

  public async cancelMyReservation(reservationId: string): Promise<ReservationCancellationResult> {
    const res = await apiFetch(`/api/my-reservations/${encodeURIComponent(reservationId)}/cancel`, {
      method: 'POST',
    });
    const json: unknown = await res.json();
    if (
      res.status === 409 &&
      isRecord(json) &&
      json.code === 'direct_booking_cancellation_requires_support'
    ) {
      throw new ReservationCancellationSupportRequiredError();
    }
    if (
      !res.ok ||
      !isRecord(json) ||
      json.success !== true ||
      json.reservationId !== reservationId ||
      (json.cancellationStatus !== undefined &&
        json.cancellationStatus !== 'cancelled' &&
        json.cancellationStatus !== 'requested')
    ) {
      throw new Error(
        isRecord(json) && typeof json.message === 'string'
          ? json.message
          : 'Não foi possível cancelar esta reserva.',
      );
    }

    return json.cancellationStatus === 'requested' ? 'requested' : 'cancelled';
  }
}

export const guestReservationsApi = new GuestReservationsApiService();
