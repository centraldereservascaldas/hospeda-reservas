import { useCallback, useEffect, useState } from 'react';
import type { Dispatch, MutableRefObject, SetStateAction } from 'react';
import type { Reservation } from '../types';
import { guestReservationsApi } from '../services/guestReservationsApi';
import { ownerApi } from '../services/ownerApi';
import type { DirectBookingOrderListItem } from '../services/checkoutApi';
import type { MainView } from '../components/MobileBottomNavigation';

export type OwnerAccessStatus =
  'loading' | 'unavailable' | 'none' | 'pending' | 'approved' | 'suspended' | 'rejected';

interface DirectBookingOrdersState {
  identityId: string | undefined;
  items: DirectBookingOrderListItem[];
  error: string;
  isLoading: boolean;
}

interface ReservationsState {
  identityId: string | undefined;
  items: Reservation[];
  error: string;
  isLoading: boolean;
}

interface OwnerAccessState {
  identityId: string | undefined;
  status: OwnerAccessStatus;
}

interface OwnerAdminState {
  identityId: string | undefined;
  isAdmin: boolean;
  canManagePayments: boolean;
}

interface UseAccountWorkspaceDataOptions {
  identityId: string | undefined;
  currentView?: MainView;
  currentViewRef: MutableRefObject<MainView>;
  setCurrentView: Dispatch<SetStateAction<MainView>>;
}

export function useAccountWorkspaceData({
  identityId,
  currentView,
  currentViewRef,
  setCurrentView,
}: UseAccountWorkspaceDataOptions) {
  const [reservationsState, setReservationsState] = useState<ReservationsState>({
    identityId: undefined,
    items: [],
    error: '',
    isLoading: false,
  });
  const reservations =
    identityId && reservationsState.identityId === identityId ? reservationsState.items : [];
  const reservationsError =
    identityId && reservationsState.identityId === identityId ? reservationsState.error : '';
  const reservationsLoading = Boolean(
    identityId && (reservationsState.identityId !== identityId || reservationsState.isLoading),
  );
  const setReservations = useCallback<Dispatch<SetStateAction<Reservation[]>>>(
    (update) => {
      setReservationsState((currentState) => {
        const currentStateMatchesAccessToken = currentState.identityId === identityId;
        const currentItems = currentStateMatchesAccessToken ? currentState.items : [];
        const items = typeof update === 'function' ? update(currentItems) : update;

        return {
          identityId,
          items,
          error: currentStateMatchesAccessToken ? currentState.error : '',
          isLoading: currentStateMatchesAccessToken ? currentState.isLoading : false,
        };
      });
    },
    [identityId],
  );
  const [directBookingOrdersState, setDirectBookingOrdersState] =
    useState<DirectBookingOrdersState>({
      identityId: undefined,
      items: [],
      error: '',
      isLoading: false,
    });
  const directBookingOrders =
    identityId && directBookingOrdersState.identityId === identityId
      ? directBookingOrdersState.items
      : [];
  const directBookingOrdersError =
    identityId && directBookingOrdersState.identityId === identityId
      ? directBookingOrdersState.error
      : '';
  const directBookingOrdersLoading = Boolean(
    identityId &&
    (currentView === undefined || currentView === 'trips') &&
    (directBookingOrdersState.identityId !== identityId || directBookingOrdersState.isLoading),
  );
  const [accountDataRefreshKey, setAccountDataRefreshKey] = useState(0);
  const refreshAccountData = useCallback((): void => {
    setAccountDataRefreshKey((currentKey) => currentKey + 1);
  }, []);
  const [ownerAccessState, setOwnerAccessState] = useState<OwnerAccessState>({
    identityId: undefined,
    status: 'none',
  });
  const ownerAccessStatus =
    ownerAccessState.identityId === identityId
      ? ownerAccessState.status
      : identityId
        ? 'loading'
        : 'none';
  const setOwnerAccessStatus = useCallback<Dispatch<SetStateAction<OwnerAccessStatus>>>(
    (update) => {
      setOwnerAccessState((currentState) => {
        const currentStatus =
          currentState.identityId === identityId
            ? currentState.status
            : identityId
              ? 'loading'
              : 'none';
        const status = typeof update === 'function' ? update(currentStatus) : update;

        return { identityId, status };
      });
    },
    [identityId],
  );
  const [ownerAdminState, setOwnerAdminState] = useState<OwnerAdminState>({
    identityId: undefined,
    isAdmin: false,
    canManagePayments: false,
  });
  const isOwnerAdmin = ownerAdminState.identityId === identityId && ownerAdminState.isAdmin;
  const ownerAdminAccess = !identityId
    ? 'signed-out'
    : ownerAdminState.identityId !== identityId
      ? 'loading'
      : ownerAdminState.isAdmin
        ? 'approved'
        : 'denied';
  const canManagePayments =
    ownerAdminState.identityId === identityId && ownerAdminState.canManagePayments;

  useEffect(() => {
    if (!identityId) {
      setReservationsState({ identityId: undefined, items: [], error: '', isLoading: false });
      setDirectBookingOrdersState({
        identityId: undefined,
        items: [],
        error: '',
        isLoading: false,
      });
      return;
    }
    let cancelled = false;
    setReservationsState((currentState) => ({
      identityId,
      items: currentState.identityId === identityId ? currentState.items : [],
      error: '',
      isLoading: true,
    }));
    void guestReservationsApi
      .getMyReservations()
      .then((items) => {
        if (!cancelled) setReservationsState({ identityId, items, error: '', isLoading: false });
      })
      .catch((error) => {
        if (!cancelled) {
          setReservationsState({
            identityId,
            items: [],
            error: 'Não foi possível carregar suas reservas. Tente novamente.',
            isLoading: false,
          });
          console.warn('Unable to load guest reservations:', error);
        }
      });
    return () => {
      cancelled = true;
    };
  }, [identityId, accountDataRefreshKey]);

  useEffect(() => {
    if (!identityId) {
      setDirectBookingOrdersState({
        identityId: undefined,
        items: [],
        error: '',
        isLoading: false,
      });
      return;
    }
    if (currentView !== undefined && currentView !== 'trips') {
      return;
    }
    let cancelled = false;
    setDirectBookingOrdersState((currentState) =>
      currentState.identityId === identityId
        ? { ...currentState, error: '', isLoading: true }
        : { identityId, items: [], error: '', isLoading: true },
    );
    void guestReservationsApi
      .getMyDirectBookingOrders()
      .then((items) => {
        if (!cancelled) {
          setDirectBookingOrdersState({ identityId, items, error: '', isLoading: false });
        }
      })
      .catch((error) => {
        if (cancelled) return;
        setDirectBookingOrdersState({
          identityId,
          items: [],
          error: 'Não foi possível carregar suas compras. Tente novamente.',
          isLoading: false,
        });
        console.warn('Unable to load guest direct booking orders:', error);
      });
    return () => {
      cancelled = true;
    };
  }, [identityId, accountDataRefreshKey, currentView]);

  useEffect(() => {
    if (!identityId) {
      setOwnerAccessState({ identityId: undefined, status: 'none' });
      setOwnerAdminState({ identityId: undefined, isAdmin: false, canManagePayments: false });
      if (currentViewRef.current === 'host' || currentViewRef.current === 'ownerAdmin') {
        setCurrentView('explore');
      }
      return;
    }
    let cancelled = false;
    setOwnerAccessState({ identityId, status: 'loading' });
    void ownerApi
      .getOwnerAccess()
      .then((status) => {
        if (!cancelled) setOwnerAccessState({ identityId, status });
      })
      .catch((error) => {
        if (!cancelled) {
          setOwnerAccessState({ identityId, status: 'unavailable' });
          console.warn('Unable to verify owner access:', error);
        }
      });
    return () => {
      cancelled = true;
    };
  }, [identityId, currentViewRef, setCurrentView]);

  useEffect(() => {
    if (!identityId) {
      setOwnerAdminState({ identityId: undefined, isAdmin: false, canManagePayments: false });
      return;
    }
    let cancelled = false;
    setOwnerAdminState({ identityId, isAdmin: false, canManagePayments: false });
    void ownerApi
      .getOwnerAdminStatus()
      .then(({ isAdmin, canManagePayments }) => {
        if (cancelled) return;
        setOwnerAdminState({ identityId, isAdmin, canManagePayments });
        if (!isAdmin && currentViewRef.current === 'ownerAdmin') {
          setCurrentView('explore');
        }
      })
      .catch(() => {
        if (cancelled) return;
        setOwnerAdminState({ identityId, isAdmin: false, canManagePayments: false });
        if (currentViewRef.current === 'ownerAdmin') setCurrentView('explore');
      });
    return () => {
      cancelled = true;
    };
  }, [identityId, currentViewRef, setCurrentView]);

  return {
    reservations,
    reservationsError,
    reservationsLoading,
    setReservations,
    directBookingOrders,
    directBookingOrdersError,
    directBookingOrdersLoading,
    refreshAccountData,
    ownerAccessStatus,
    setOwnerAccessStatus,
    isOwnerAdmin,
    ownerAdminAccess,
    canManagePayments,
  };
}
