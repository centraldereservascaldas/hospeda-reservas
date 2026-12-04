import { useCallback, useState } from 'react';
import type { Dispatch, SetStateAction } from 'react';
import type { Reservation, ReservationCancellationResult } from '../types';
import { guestReservationsApi } from '../services/guestReservationsApi';
import { ownerApi } from '../services/ownerApi';
import type { MainView } from '../components/MobileBottomNavigation';
import type { AccountModalMode } from './useAccountSession';
import { apiFetch } from '../services/apiFetch';
import type { OwnerAccessStatus } from './useAccountWorkspaceData';

interface AccountActionsApi {
  cancelMyReservation(reservationId: string): Promise<void | ReservationCancellationResult>;
  getMyReservations(): Promise<Reservation[]>;
}

interface UseAccountActionsOptions {
  identityId?: string;
  ownerAccessStatus: OwnerAccessStatus;
  isOwnerAdmin: boolean;
  setReservations: Dispatch<SetStateAction<Reservation[]>>;
  setOwnerAccessStatus: Dispatch<SetStateAction<OwnerAccessStatus>>;
  setAccountModalMode: Dispatch<SetStateAction<AccountModalMode>>;
  setAuthCallbackNotice: Dispatch<SetStateAction<string>>;
  setCurrentView: Dispatch<SetStateAction<MainView>>;
  api?: AccountActionsApi;
  ownerAccessApi?: Pick<typeof ownerApi, 'requestOwnerAccess'>;
  signOut?: () => Promise<void>;
}

const defaultSignOut = async () => {
  const response = await apiFetch('/api/auth/logout', { method: 'POST' });
  if (!response.ok) throw new Error('Não foi possível encerrar a sessão.');
};

export function useAccountActions({
  identityId,
  ownerAccessStatus,
  isOwnerAdmin,
  setReservations,
  setOwnerAccessStatus,
  setAccountModalMode,
  setAuthCallbackNotice,
  setCurrentView,
  api = guestReservationsApi,
  ownerAccessApi = ownerApi,
  signOut = defaultSignOut,
}: UseAccountActionsOptions) {
  const [ownerRequestLoading, setOwnerRequestLoading] = useState(false);

  const handleCancelReservation = useCallback(
    async (reservationId: string) => {
      if (!identityId) throw new Error('Entre na sua conta para solicitar o cancelamento.');
      const result = await api.cancelMyReservation(reservationId);
      if (result === 'requested') return result;

      setReservations((current) =>
        current.map((reservation) =>
          reservation.id === reservationId ? { ...reservation, status: 'cancelled' } : reservation,
        ),
      );
      try {
        const refreshed = await api.getMyReservations();
        setReservations(
          refreshed.map((reservation) =>
            reservation.id === reservationId
              ? { ...reservation, status: 'cancelled' }
              : reservation,
          ),
        );
      } catch {
        // Keep the PMS-confirmed cancellation visible if the refresh fails.
      }
      return result;
    },
    [identityId, api, setReservations],
  );

  const handleRequestOwnerAccess = useCallback(async () => {
    if (!identityId) {
      setAccountModalMode('login');
      return;
    }
    setOwnerRequestLoading(true);
    try {
      const status = await ownerAccessApi.requestOwnerAccess();
      setOwnerAccessStatus(status);
      if (status === 'pending') {
        setAuthCallbackNotice(
          'Solicitação de acesso ao painel de proprietário enviada para análise.',
        );
      }
    } catch (error) {
      setAuthCallbackNotice(
        error instanceof Error ? error.message : 'Não foi possível solicitar acesso ao painel.',
      );
      setOwnerAccessStatus('unavailable');
    } finally {
      setOwnerRequestLoading(false);
    }
  }, [
    identityId,
    ownerAccessApi,
    setAccountModalMode,
    setAuthCallbackNotice,
    setOwnerAccessStatus,
  ]);

  const handleSetCurrentView = useCallback(
    (view: MainView) => {
      if (view === 'host' && ownerAccessStatus !== 'approved') return;
      if (view === 'ownerAdmin' && !isOwnerAdmin) return;
      setCurrentView(view);
    },
    [isOwnerAdmin, ownerAccessStatus, setCurrentView],
  );

  return {
    ownerRequestLoading,
    handleCancelReservation,
    handleRequestOwnerAccess,
    handleSetCurrentView,
    handleSignOut: signOut,
  };
}
