/**
 * @license
 * SPDX-License-Identifier: Apache-2.0
 */

import { lazy, Suspense, useEffect, useState } from 'react';
import { MeasurementPreferences } from './components/MeasurementPreferences';
import { getAuthCallbackError } from './utils/authCallback';
import { MarketplaceApp } from './MarketplaceApp';
import { CheckoutLoadingSkeleton } from './components/booking/CheckoutLoadingSkeleton';
import { usePageMetadata } from './hooks/usePageMetadata';
import { useAccountSession } from './hooks/useAccountSession';
import { LegalDocumentPage } from './components/LegalDocumentPage';
import { NotFoundPage } from './components/NotFoundPage';
import { getAppRoute } from './utils/appRoute';

const CheckoutResumePage = lazy(() =>
  import('./components/booking/CheckoutResumePage').then(({ CheckoutResumePage }) => ({
    default: CheckoutResumePage,
  })),
);

const ExistingReservationCheckout = lazy(() =>
  import('./components/booking/ExistingReservationCheckout').then(
    ({ ExistingReservationCheckout }) => ({ default: ExistingReservationCheckout }),
  ),
);

const RecoveryLinkConfirmationPage = lazy(() =>
  import('./components/account/RecoveryLinkConfirmationPage').then(
    ({ RecoveryLinkConfirmationPage }) => ({ default: RecoveryLinkConfirmationPage }),
  ),
);

const CieloCheckoutPreviewPage = lazy(() =>
  import('./components/booking/CieloCheckoutPreviewPage').then(({ CieloCheckoutPreviewPage }) => ({
    default: CieloCheckoutPreviewPage,
  })),
);

const PaymentConfirmationPreview = lazy(() =>
  import('./components/booking/PaymentConfirmationPreview').then(
    ({ PaymentConfirmationPreview }) => ({ default: PaymentConfirmationPreview }),
  ),
);

const ImobSysPreviewPage = lazy(() => import('./components/ImobSysPreviewPage'));
const PartnerSandboxCheckout = lazy(() =>
  import('./components/booking/PartnerSandboxCheckout').then(({ PartnerSandboxCheckout }) => ({
    default: PartnerSandboxCheckout,
  })),
);
const PartnerSandboxOperations = lazy(() =>
  import('./components/booking/PartnerSandboxOperations').then(({ PartnerSandboxOperations }) => ({
    default: PartnerSandboxOperations,
  })),
);
const ImobSysPropertyPage = lazy(() => import('./components/ImobSysPropertyPage'));

const initialAuthCallbackError = getAuthCallbackError(window.location.search, window.location.hash);

function CheckoutResumeEntry({ reference }: { reference: string }) {
  const { accountSession } = useAccountSession({
    initialHash: window.location.hash,
    initialAuthCallbackError,
  });

  return (
    <CheckoutResumePage
      reference={reference}
      isAuthenticated={Boolean(accountSession?.user.email_verified_at)}
    />
  );
}

export default function App() {
  const [pathname, setPathname] = useState(() => window.location.pathname);
  usePageMetadata(pathname);

  useEffect(() => {
    const handlePopState = () => setPathname(window.location.pathname);
    window.addEventListener('popstate', handlePopState);
    return () => window.removeEventListener('popstate', handlePopState);
  }, []);

  const route = getAppRoute(pathname, import.meta.env.DEV, window.location.hostname);

  if (route.type === 'imobsys-preview') {
    return (
      <Suspense fallback={<main role="status">Carregando imóveis…</main>}>
        <ImobSysPreviewPage />
      </Suspense>
    );
  }
  if (route.type === 'imobsys-property') {
    return (
      <Suspense fallback={<main role="status">Carregando imóvel…</main>}>
        <ImobSysPropertyPage />
      </Suspense>
    );
  }
  if (route.type === 'payment-confirmation-preview') {
    return (
      <Suspense fallback={<main role="status">Carregando prévia…</main>}>
        <PaymentConfirmationPreview />
      </Suspense>
    );
  }
  if (route.type === 'cielo-checkout-preview') {
    return (
      <Suspense
        fallback={
          <main className="min-h-screen bg-[#f7f4ee] p-8" role="status">
            Carregando prévia…
          </main>
        }
      >
        <CieloCheckoutPreviewPage />
      </Suspense>
    );
  }

  if (route.type === 'partner-operations-preview') {
    return (
      <Suspense fallback={<main role="status">Carregando prévia…</main>}>
        <PartnerSandboxOperations />
      </Suspense>
    );
  }

  if (route.type === 'admin-partner-checkout') {
    return (
      <Suspense fallback={<CheckoutLoadingSkeleton fullPage label="Abrindo a fila de pedidos" />}>
        <PartnerSandboxOperations />
      </Suspense>
    );
  }

  if (route.type === 'partner-checkout-preview') {
    return (
      <Suspense fallback={<main role="status">Carregando prévia…</main>}>
        <PartnerSandboxCheckout />
      </Suspense>
    );
  }

  if (route.type === 'imobsys-checkout') {
    return (
      <Suspense fallback={<CheckoutLoadingSkeleton fullPage label="Preparando o checkout" />}>
        <PartnerSandboxCheckout />
      </Suspense>
    );
  }

  if (route.type === 'legal') {
    return <LegalDocumentPage slug={route.slug} />;
  }
  if (route.type === 'auth-confirmation') {
    return (
      <Suspense
        fallback={
          <main className="min-h-screen bg-[#f7f4ee] px-4 py-8 text-neutral-700" role="status">
            Confirmando seu acesso…
          </main>
        }
      >
        <RecoveryLinkConfirmationPage />
      </Suspense>
    );
  }

  if (route.type === 'existing-reservation-checkout') {
    return (
      <Suspense
        fallback={<CheckoutLoadingSkeleton fullPage label="Consultando os dados da reserva" />}
      >
        <ExistingReservationCheckout code={route.code} />
      </Suspense>
    );
  }

  if (route.type === 'checkout-resume') {
    return (
      <>
        <MeasurementPreferences showReopenButton />
        <Suspense
          fallback={
            <main className="min-h-screen bg-[#f7f4ee] px-4 py-8 text-neutral-700" role="status">
              Abrindo seu pedido…
            </main>
          }
        >
          <CheckoutResumeEntry reference={route.reference} />
        </Suspense>
      </>
    );
  }

  if (route.type === 'not-found') {
    return <NotFoundPage />;
  }

  return (
    <>
      <MarketplaceApp initialAuthCallbackError={initialAuthCallbackError} />
      <MeasurementPreferences />
    </>
  );
}
