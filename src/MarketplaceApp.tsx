/**
 * @license
 * SPDX-License-Identifier: Apache-2.0
 */

import { Suspense, lazy, useEffect, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import type { Currency, Property, SearchFilters } from './types';
import { Header } from './components/Header';
import { AuthCallbackNotice } from './components/account/AuthCallbackNotice';
import { CategoryBar } from './components/search/CategoryBar';
import {
  MobileBottomNavigation,
  resolveMobileNavigationTarget,
} from './components/MobileBottomNavigation';
import type { MainView } from './components/MobileBottomNavigation';
import { AppFooter } from './components/AppFooter';
import { SofiaAssistantTrigger } from './components/assistant/SofiaAssistantTrigger';
import { MainContentRouter } from './components/MainContentRouter';
import { AppOverlayLayer } from './components/AppOverlayLayer';
import { CheckoutRecoveryPage } from './components/booking/CheckoutRecoveryPage';
import type { AppOverlayBookingPayload } from './types/booking';
import {
  buildHomeUrl,
  buildCondominiumDirectoryUrl,
  createDefaultSearchFilters,
  parseSearchFilters,
} from './utils/searchUrlState';
import { getAccommodationIdFromPath } from './utils/accommodationPageUrl';
import { StaysSearchWidget } from './components/search/StaysSearchWidget';
import { useSearchUrlSync } from './hooks/useSearchUrlSync';
import { PAGE_METADATA_NAVIGATION_EVENT } from './utils/navigationEvents';
import type { CondominiumSummary } from './utils/condominiumCatalog';
import { useAccommodationCatalog } from './hooks/useAccommodationCatalog';
import { useExploreCatalogViewModel } from './hooks/useExploreCatalogViewModel';
import {
  PROPERTY_DETAIL_RETURN_FOCUS_PROPERTY,
  useAccommodationRouting,
} from './hooks/useAccommodationRouting';
import { useAccountWorkspaceData } from './hooks/useAccountWorkspaceData';
import { useAccountSession } from './hooks/useAccountSession';
import { useAccommodationSearch } from './hooks/useAccommodationSearch';
import type { AccommodationWidgetSearchParams } from './hooks/useAccommodationSearch';
import { useAccountActions } from './hooks/useAccountActions';
import { useSavedPropertyIds } from './hooks/useSavedPropertyIds';
import { CHECKOUT_MODAL_HISTORY_ENTRY, useAppOverlayActions } from './hooks/useAppOverlayActions';
import { focusWithoutScrolling } from './utils/focus';
import { countOccupancyGuests } from './utils/guestCounts';
import { isNewCheckoutPath } from './utils/checkoutDraft';
import { useCheckoutDraftRecovery } from './hooks/useCheckoutDraftRecovery';

const DesignSystemPage = lazy(() =>
  import('./components/DesignSystemPage').then(({ DesignSystemPage: page }) => ({ default: page })),
);

type MarketplaceAppProps = {
  initialAuthCallbackError: string;
};

export function MarketplaceApp({ initialAuthCallbackError }: MarketplaceAppProps) {
  const {
    properties,
    catalogProperties,
    setProperties,
    catalogLoading,
    catalogLoadError,
    retryCatalog,
  } = useAccommodationCatalog();

  const { savedPropertyIds, toggleSavedProperty } = useSavedPropertyIds();

  // Currency & Display preferences
  const [currency, setCurrency] = useState<Currency>('BRL');
  const showTotalWithTaxes = true;
  const [viewMode, setViewMode] = useState<'grid' | 'map'>('grid');
  const [currentView, setCurrentView] = useState<MainView>('explore');
  const accountButtonRef = useRef<HTMLButtonElement>(null);
  const currentViewRef = useRef(currentView);
  currentViewRef.current = currentView;
  const {
    accountSession,
    setAccountSession,
    accountModalMode,
    setAccountModalMode,
    authCallbackNotice,
    setAuthCallbackNotice,
  } = useAccountSession({
    initialHash: window.location.hash,
    initialAuthCallbackError,
  });

  useEffect(() => {
    if (!accountSession?.user.email_verified_at) return;
    const returnUrl = new URLSearchParams(window.location.search).get('retorno');
    if (!returnUrl) return;

    try {
      const target = new URL(returnUrl, window.location.origin);
      if (target.origin === window.location.origin) window.location.assign(target.toString());
    } catch {
      return;
    }
  }, [accountSession]);
  const {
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
  } = useAccountWorkspaceData({
    identityId: accountSession?.user.email_verified_at ? accountSession.user.id : undefined,
    currentView,
    currentViewRef,
    setCurrentView,
  });
  const {
    ownerRequestLoading,
    handleCancelReservation,
    handleRequestOwnerAccess,
    handleSetCurrentView,
    handleSignOut,
  } = useAccountActions({
    identityId: accountSession?.user.email_verified_at ? accountSession.user.id : undefined,
    ownerAccessStatus,
    isOwnerAdmin,
    setReservations,
    setOwnerAccessStatus,
    setAccountModalMode,
    setAuthCallbackNotice,
    setCurrentView,
  });

  // Modals & Active selections
  const [isSearchOpen, setIsSearchOpen] = useState(false);
  const [isFilterOpen, setIsFilterOpen] = useState(false);
  const [isCreateListingOpen, setIsCreateListingOpen] = useState(false);
  const [isSofiaOpen, setIsSofiaOpen] = useState(false);
  const [selectedProperty, setSelectedProperty] = useState<Property | null>(null);
  const catalogFocusRef = useRef<HTMLElement>(null);
  const previousSelectedPropertyRef = useRef<Property | null>(null);
  useEffect(() => {
    const returnedToCatalog =
      previousSelectedPropertyRef.current !== null && selectedProperty === null;
    previousSelectedPropertyRef.current = selectedProperty;
    if (!returnedToCatalog) return;
    const frame = window.requestAnimationFrame(() => {
      const historyState: unknown = window.history.state;
      const returnFocusPropertyId =
        historyState &&
        typeof historyState === 'object' &&
        PROPERTY_DETAIL_RETURN_FOCUS_PROPERTY in historyState &&
        typeof historyState[PROPERTY_DETAIL_RETURN_FOCUS_PROPERTY] === 'string'
          ? historyState[PROPERTY_DETAIL_RETURN_FOCUS_PROPERTY]
          : null;
      const propertyTrigger = returnFocusPropertyId
        ? Array.from(document.querySelectorAll<HTMLElement>('[data-property-detail-trigger]')).find(
            (element) => element.dataset.propertyDetailTrigger === returnFocusPropertyId,
          )
        : null;
      focusWithoutScrolling(propertyTrigger ?? catalogFocusRef.current);
    });
    return () => window.cancelAnimationFrame(frame);
  }, [selectedProperty]);
  const [selectedCondominium, setSelectedCondominium] = useState<CondominiumSummary | null>(null);
  const restoreSearchFromUrlRef = useRef<(filters: SearchFilters) => void>(() => {});
  const [bookingPayload, setBookingPayload] = useState<AppOverlayBookingPayload | null>(null);
  const bookingPayloadRef = useRef(bookingPayload);
  bookingPayloadRef.current = bookingPayload;
  const [checkoutNavigation, setCheckoutNavigation] = useState(0);
  const checkoutRecovery = useCheckoutDraftRecovery(
    properties,
    catalogLoading,
    bookingPayload,
    setBookingPayload,
    checkoutNavigation,
  );

  useEffect(() => {
    const handlePopState = () => {
      const state: unknown = window.history.state;
      const isCheckoutModalEntry =
        state !== null &&
        typeof state === 'object' &&
        CHECKOUT_MODAL_HISTORY_ENTRY in state &&
        (state as Record<string, unknown>)[CHECKOUT_MODAL_HISTORY_ENTRY] === true;

      if (isNewCheckoutPath(window.location.pathname)) {
        setBookingPayload(null);
        setCheckoutNavigation((value) => value + 1);
      } else if (bookingPayloadRef.current && !isCheckoutModalEntry) {
        setBookingPayload(null);
      }
    };

    window.addEventListener('popstate', handlePopState);
    return () => window.removeEventListener('popstate', handlePopState);
  }, []);

  // Search & Filter State
  const [filters, setFilters] = useState<SearchFilters>(() => {
    const initialFilters = parseSearchFilters(window.location.search);
    return window.location.pathname.replace(/\/$/, '') === '/condominios'
      ? { ...initialFilters, category: 'condominiums' }
      : initialFilters;
  });
  const defaultFilters = createDefaultSearchFilters();
  useSearchUrlSync(filters);
  useEffect(() => {
    const restoreFiltersFromLocation = () => {
      const nextFilters = parseSearchFilters(window.location.search);
      setFilters(
        window.location.pathname.replace(/\/$/, '') === '/condominios'
          ? { ...nextFilters, category: 'condominiums' }
          : nextFilters,
      );
    };
    window.addEventListener('popstate', restoreFiltersFromLocation);
    return () => window.removeEventListener('popstate', restoreFiltersFromLocation);
  }, []);
  const {
    handleSelectProperty,
    handleClosePropertyDetail,
    propertyRouteStatus,
    retryPropertyRoute,
  } = useAccommodationRouting({
    properties,
    selectedProperty,
    setSelectedProperty,
    setFilters,
    restoreSearchFromUrlRef,
  });

  const {
    handleStaysWidgetSearch: searchAccommodations,
    retryLastSearch,
    availabilitySearchState,
    searchPagination,
    loadMoreSearchResults,
  } = useAccommodationSearch({
    setProperties,
    setFilters,
    restoreSearchFromUrlRef,
  });

  const handleStaysWidgetSearch: typeof searchAccommodations = (...args) => {
    if (
      window.location.pathname !== '/s/homes' &&
      !getAccommodationIdFromPath(window.location.pathname)
    ) {
      window.history.pushState(window.history.state, '', `/s/homes${window.location.search}`);
      window.dispatchEvent(new Event(PAGE_METADATA_NAVIGATION_EVENT));
    }
    return searchAccommodations(...args);
  };

  const {
    filteredProperties,
    availableCategories,
    condominiums,
    isCondominiumView,
    catalogStatus,
    activeFilterCount,
    savedPropertiesList,
  } = useExploreCatalogViewModel({
    properties,
    filters,
    savedPropertyIds,
    catalogLoading,
    catalogLoadError,
    hasMoreSearchResults: searchPagination.hasMore,
  });

  const handleRemoveDestinationFilter = () => {
    void handleStaysWidgetSearch({
      checkIn: filters.checkIn,
      checkOut: filters.checkOut,
      dateFlexibility: filters.dateFlexibility,
      persons: countOccupancyGuests(filters.guests),
      guests: filters.guests,
    });
  };

  const handleRemoveDateFilter = () => {
    void handleStaysWidgetSearch({
      checkIn: '',
      checkOut: '',
      persons: countOccupancyGuests(filters.guests),
      guests: filters.guests,
      destination: filters.destination,
      propertyId: filters.destinationPropertyId,
    });
  };

  const handleRemoveGuestFilter = () => {
    const guests = { ...defaultFilters.guests };
    void handleStaysWidgetSearch({
      checkIn: filters.checkIn,
      checkOut: filters.checkOut,
      dateFlexibility: filters.dateFlexibility,
      persons: countOccupancyGuests(guests),
      guests,
      destination: filters.destination,
      propertyId: filters.destinationPropertyId,
    });
  };

  const handleSelectCategory = (categoryId: string) => {
    const isCondominiumRoute = window.location.pathname.replace(/\/$/, '') === '/condominios';
    if ((categoryId === 'condominiums') === isCondominiumRoute) {
      setFilters((current) => ({ ...current, category: categoryId }));
      return;
    }

    const navigate = () => {
      window.history.pushState(
        window.history.state,
        '',
        categoryId === 'condominiums'
          ? buildCondominiumDirectoryUrl(window.location.search)
          : buildHomeUrl(window.location.search),
      );
      setFilters({ ...createDefaultSearchFilters(), category: categoryId });
      setViewMode('grid');
      window.dispatchEvent(new Event(PAGE_METADATA_NAVIGATION_EVENT));
    };
    const transitionDocument = document as Document & {
      startViewTransition?: (update: () => void) => unknown;
      activeViewTransition?: unknown;
    };
    if (
      typeof transitionDocument.startViewTransition === 'function' &&
      !transitionDocument.activeViewTransition &&
      !(window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false)
    ) {
      try {
        transitionDocument.startViewTransition(() => flushSync(navigate));
        return;
      } catch {
        navigate();
        return;
      }
    }
    navigate();
  };

  const handleClearSearchFilters = () => {
    setFilters(defaultFilters);
    void handleStaysWidgetSearch({
      checkIn: '',
      checkOut: '',
      persons: countOccupancyGuests(defaultFilters.guests),
      guests: defaultFilters.guests,
    });
  };

  const handleClearPropertyRefinements = () => {
    setFilters((previous) => ({
      ...previous,
      minPrice: defaultFilters.minPrice,
      maxPrice: defaultFilters.maxPrice,
      propertyTypes: [],
      amenities: [],
      minBedrooms: defaultFilters.minBedrooms,
      minBeds: defaultFilters.minBeds ?? 0,
      minBaths: defaultFilters.minBaths,
      superhostOnly: false,
      instantBookOnly: false,
    }));
  };

  const handleClearCatalogFilters = () => {
    setFilters((previous) => ({
      ...previous,
      category: 'all',
      minPrice: defaultFilters.minPrice,
      maxPrice: defaultFilters.maxPrice,
      propertyTypes: [],
      amenities: [],
      minBedrooms: defaultFilters.minBedrooms,
      minBeds: defaultFilters.minBeds ?? 0,
      minBaths: defaultFilters.minBaths,
      superhostOnly: false,
      instantBookOnly: false,
    }));
  };

  const {
    handleAddNewProperty,
    handleStartBooking,
    handleCloseBooking,
    handleAssistantApplyFilters,
    handleSelectPropertyFromSofia,
  } = useAppOverlayActions({
    currency,
    setProperties,
    setFilters,
    setIsSofiaOpen,
    setBookingPayload,
    onCheckoutNavigation: () => setCheckoutNavigation((value) => value + 1),
    onSelectProperty: handleSelectProperty,
  });

  const handleCloseCheckout = () => handleCloseBooking(bookingPayloadRef.current);

  if (window.location.pathname.replace(/\/+$/, '') === '/design-system') {
    if (import.meta.env.DEV) {
      return (
        <Suspense
          fallback={
            <main role="status" className="p-8">
              Carregando design system…
            </main>
          }
        >
          <DesignSystemPage isAdmin={isOwnerAdmin} isDevelopment />
        </Suspense>
      );
    }

    if (ownerAdminAccess === 'approved') {
      return (
        <Suspense
          fallback={
            <main role="status" className="p-8">
              Carregando design system…
            </main>
          }
        >
          <DesignSystemPage isAdmin isDevelopment={false} />
        </Suspense>
      );
    }

    const accessMessage =
      ownerAdminAccess === 'loading'
        ? 'Verificando acesso administrativo…'
        : ownerAdminAccess === 'signed-out'
          ? 'Entre na sua conta administrativa para acessar esta referência.'
          : 'Esta referência está disponível somente para administradores.';

    return (
      <main className="flex min-h-screen items-center justify-center bg-[#f8f7f4] px-5 py-12 text-neutral-900">
        <section className="w-full max-w-md rounded-3xl border border-neutral-200 bg-white p-7 text-center shadow-sm">
          <h1 className="text-xl font-bold">Acesso restrito</h1>
          <p
            role={ownerAdminAccess === 'loading' ? 'status' : undefined}
            className="mt-2 text-sm leading-6 text-neutral-600"
          >
            {accessMessage}
          </p>
          <a
            href="/"
            className="mt-6 inline-flex min-h-11 items-center justify-center rounded-full bg-orange-600 px-5 text-sm font-bold text-white hover:bg-orange-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-600"
          >
            Voltar ao site
          </a>
        </section>
      </main>
    );
  }

  const handleOpenSuggestedProperty = (
    property: Property,
    params: AccommodationWidgetSearchParams,
  ) => {
    setFilters((current) => ({
      ...current,
      checkIn: params.checkIn,
      checkOut: params.checkOut,
      guests: params.guests ?? current.guests,
    }));
    handleSelectProperty(property);
  };

  if (
    isNewCheckoutPath(window.location.pathname) &&
    !bookingPayload &&
    checkoutRecovery.status !== 'idle'
  ) {
    return (
      <CheckoutRecoveryPage
        status={checkoutRecovery.status}
        onRetry={checkoutRecovery.retry}
        onBack={() => {
          if (window.history.state?.[CHECKOUT_MODAL_HISTORY_ENTRY]) window.history.back();
          else window.location.assign('/');
        }}
      />
    );
  }

  return (
    <div className="min-h-screen flex flex-col bg-transparent text-neutral-900 [overflow-anchor:none] selection:bg-orange-500/20 selection:text-orange-950">
      {authCallbackNotice && (
        <AuthCallbackNotice
          message={authCallbackNotice}
          isError={Boolean(initialAuthCallbackError)}
          onDismiss={() => setAuthCallbackNotice('')}
        />
      )}

      {/* Main Header */}
      <Header
        onOpenSearch={() => setIsSearchOpen(true)}
        currentView={currentView}
        setCurrentView={handleSetCurrentView}
        currency={currency}
        setCurrency={setCurrency}
        tripsCount={reservations.filter((r) => r.status === 'confirmed').length}
        searchSummaryText={filters.destination || undefined}
        searchDateSummary={
          filters.checkIn && filters.checkOut
            ? `${new Date(`${filters.checkIn}T12:00:00`).toLocaleDateString('pt-BR', { day: 'numeric', month: 'short' })} - ${new Date(`${filters.checkOut}T12:00:00`).toLocaleDateString('pt-BR', { day: 'numeric', month: 'short' })}`
            : 'Qualquer dia'
        }
        searchGuestSummary={`${countOccupancyGuests(filters.guests)} ${countOccupancyGuests(filters.guests) === 1 ? 'hóspede' : 'hóspedes'}`}
        onCreateListing={() => setIsCreateListingOpen(true)}
        categories={availableCategories}
        selectedCategory={filters.category}
        onSelectCategory={handleSelectCategory}
        accountName={String(accountSession?.user.name || '')}
        accountEmail={accountSession?.user.email || ''}
        isAccountConnected={Boolean(accountSession?.user.email_verified_at)}
        onOpenAccount={setAccountModalMode}
        accountButtonRef={accountButtonRef}
        onSignOut={handleSignOut}
        ownerAccessStatus={ownerAccessStatus}
        ownerRequestLoading={ownerRequestLoading}
        onRequestOwnerAccess={handleRequestOwnerAccess}
        isOwnerAdmin={isOwnerAdmin}
        toolbar={(compactSearch) =>
          currentView === 'explore' ? (
            <CategoryBar
              availableCategories={availableCategories}
              selectedCategory={filters.category}
              onSelectCategory={handleSelectCategory}
              onOpenFilters={() => setIsFilterOpen(true)}
              activeFilterCount={activeFilterCount}
              isCondominiumView={isCondominiumView}
              compact={compactSearch}
              searchBar={
                <StaysSearchWidget
                  variant="hero"
                  currentFilters={filters}
                  onSearchInApp={handleStaysWidgetSearch}
                  onOpenAssistant={() => setIsSofiaOpen(true)}
                />
              }
            />
          ) : null
        }
      />

      <MainContentRouter
        currentView={currentView}
        catalogFocusRef={catalogFocusRef}
        isCondominiumView={isCondominiumView}
        viewMode={viewMode}
        filters={filters}
        activeFilterCount={activeFilterCount}
        defaultFilters={defaultFilters}
        currency={currency}
        filteredProperties={filteredProperties}
        catalogStatus={catalogStatus}
        catalogLoading={catalogLoading}
        onRetryCatalog={retryCatalog}
        searchPagination={searchPagination}
        onLoadMoreSearchResults={loadMoreSearchResults}
        availabilitySearchState={availabilitySearchState}
        hasAvailableSearchResults={properties.length > 0}
        onRetryAvailabilitySearch={retryLastSearch}
        onOpenSearch={() => setIsSearchOpen(true)}
        savedPropertyIds={savedPropertyIds}
        savedProperties={savedPropertiesList}
        showTotalWithTaxes={showTotalWithTaxes}
        condominiums={condominiums}
        reservations={reservations}
        directBookingOrders={directBookingOrders}
        directBookingOrdersError={directBookingOrdersError}
        reservationsError={reservationsError}
        reservationsLoading={reservationsLoading}
        directBookingOrdersLoading={directBookingOrdersLoading}
        onRetryAccountData={refreshAccountData}
        onOpenAccount={setAccountModalMode}
        selectedProperty={selectedProperty}
        propertyRouteStatus={propertyRouteStatus}
        onRetryPropertyRoute={retryPropertyRoute}
        identityId={accountSession?.user.email_verified_at ? accountSession.user.id : undefined}
        ownerAccessStatus={ownerAccessStatus}
        isOwnerAdmin={isOwnerAdmin}
        canManagePayments={canManagePayments}
        onFiltersChange={setFilters}
        onRemoveDestinationFilter={handleRemoveDestinationFilter}
        onRemoveDateFilter={handleRemoveDateFilter}
        onRemoveGuestFilter={handleRemoveGuestFilter}
        onClearPropertyRefinements={handleClearPropertyRefinements}
        onClearCatalogFilters={handleClearCatalogFilters}
        onSearchInApp={handleStaysWidgetSearch}
        onOpenSuggestedProperty={handleOpenSuggestedProperty}
        onSelectCondominium={setSelectedCondominium}
        onToggleSave={toggleSavedProperty}
        onSelectProperty={handleSelectProperty}
        onClosePropertyDetail={handleClosePropertyDetail}
        onResetFilters={handleClearSearchFilters}
        onCancelReservation={handleCancelReservation}
        onExploreMore={() => {
          setCurrentView('explore');
          window.scrollTo(0, 0);
        }}
      />

      {!selectedProperty && (
        <MobileBottomNavigation
          currentView={currentView}
          onNavigate={(view) => {
            setCurrentView(resolveMobileNavigationTarget(view, ownerAccessStatus === 'approved'));
            window.scrollTo(0, 0);
          }}
          showHost={ownerAccessStatus === 'approved'}
          hasSavedProperties={savedPropertyIds.length > 0}
          hasConfirmedReservations={reservations.some(
            (reservation) => reservation.status === 'confirmed',
          )}
        />
      )}

      <AppFooter currency={currency} onCreateListing={() => setIsCreateListingOpen(true)} />

      <SofiaAssistantTrigger
        onOpen={() => setIsSofiaOpen(true)}
        showMobileFloating={
          isCondominiumView ||
          (currentView !== 'explore' && currentView !== 'trips' && currentView !== 'wishlists')
        }
        compactMobileFloating={isCondominiumView && filteredProperties.length === 0}
      />

      <AppOverlayLayer
        currency={currency}
        filters={filters}
        defaultFilters={defaultFilters}
        setFilters={setFilters}
        selectedProperty={selectedProperty}
        selectedCondominium={selectedCondominium}
        bookingPayload={bookingPayload}
        checkoutGuestPrefill={{
          fullName: String(accountSession?.user.name || ''),
          email: accountSession?.user.email || '',
          phone: String(accountSession?.user.phone || ''),
        }}
        canShareImobSysLink={Boolean(accountSession?.user.email_verified_at)}
        onAccountSessionChange={setAccountSession}
        accountModalMode={accountModalMode}
        accountReturnFocusRef={accountButtonRef}
        catalogFocusRef={catalogFocusRef}
        savedPropertyIds={savedPropertyIds}
        properties={properties}
        catalogProperties={catalogProperties}
        hasMoreSearchResults={searchPagination.hasMore}
        isSofiaOpen={isSofiaOpen}
        isSearchOpen={isSearchOpen}
        isFilterOpen={isFilterOpen}
        isCreateListingOpen={isCreateListingOpen}
        onClosePropertyDetail={handleClosePropertyDetail}
        onStartBooking={handleStartBooking}
        onToggleSave={toggleSavedProperty}
        onCloseCondominium={() => setSelectedCondominium(null)}
        onCloseSofia={() => setIsSofiaOpen(false)}
        onSelectPropertyFromSofia={handleSelectPropertyFromSofia}
        onApplySofiaFilters={handleAssistantApplyFilters}
        onCloseCheckout={handleCloseCheckout}
        onCloseAccount={() => setAccountModalMode(null)}
        onCloseSearch={() => setIsSearchOpen(false)}
        onCloseFilter={() => setIsFilterOpen(false)}
        onCloseCreateListing={() => setIsCreateListingOpen(false)}
        onAddProperty={handleAddNewProperty}
        onSearchInApp={handleStaysWidgetSearch}
      />
    </div>
  );
}
