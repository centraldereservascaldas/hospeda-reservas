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
import { existingReservationCodeFromPath } from './utils/checkoutUrl';
import { NotFoundPage } from './components/NotFoundPage';
import { NEW_CHECKOUT_PATH } from './utils/checkoutDraft';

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

  return <CheckoutResumePage reference={reference} isAuthenticated={Boolean(accountSession?.user.email_verified_at)} />;
}

export default function App() {
  const [pathname, setPathname] = useState(() => window.location.pathname);
  usePageMetadata(pathname);

  useEffect(() => {
    const handlePopState = () => setPathname(window.location.pathname);
    window.addEventListener('popstate', handlePopState);
    return () => window.removeEventListener('popstate', handlePopState);
  }, []);

  const checkoutResumeReference =
    /^\/checkout\/([A-Za-z0-9]{40})(?:\/(?:pagamento-confirmado|pagamento-recusado))?$/.exec(
      pathname,
    )?.[1];
  const existingReservationCode = existingReservationCodeFromPath(pathname);
  const normalizedPathname = pathname.replace(/\/+$/, '') || '/';
  const isPropertyPath =
    /^(?:\/[a-z]{2})?\/(?:apartamento|apartment)\/[a-zA-Z0-9_-]+(?:\/.*)?$/i.test(
      normalizedPathname,
    );
  const isReservationPath = /^\/reservar\/[a-zA-Z0-9_-]+(?:\/.*)?$/i.test(normalizedPathname);
  const isCheckoutPath = /^\/checkout\/[a-zA-Z0-9_-]+(?:\/.*)?$/i.test(normalizedPathname);
  const isLocalizedCatalogPath = /^\/(?:[a-z]{2}(?:\/search)?|search)$/i.test(normalizedPathname);
  const legalSlug =
    normalizedPathname === '/contrato'
      ? 'contrato'
      : normalizedPathname === '/privacidade'
        ? 'privacidade'
        : normalizedPathname === '/termos'
          ? 'termos'
          : normalizedPathname === '/cancelamento'
            ? 'cancelamento'
            : null;

  const checkoutPreviewAllowed =
    import.meta.env.DEV || ['127.0.0.1', 'localhost'].includes(window.location.hostname);

  if (
    import.meta.env.DEV &&
    (normalizedPathname === '/imobsys' || normalizedPathname === '/parceiros')
  ) {
    return (
      <Suspense fallback={<main role="status">Carregando imóveis…</main>}>
        <ImobSysPreviewPage />
      </Suspense>
    );
  }
  if (
    /^\/apartamento\/(?:imobsys|parceiro)-crcn-[1-9]\d*-[1-9]\d*(?:\/[a-z0-9-]+)?$/.test(
      normalizedPathname,
    )
  ) {
    return (
      <Suspense fallback={<main role="status">Carregando imóvel…</main>}>
        <ImobSysPropertyPage />
      </Suspense>
    );
  }

  if (checkoutPreviewAllowed && pathname === '/checkout-preview/pagamento-confirmado') {
    return (
      <Suspense fallback={<main role="status">Carregando prévia…</main>}>
        <PaymentConfirmationPreview />
      </Suspense>
    );
  }

  if (checkoutPreviewAllowed && pathname === '/checkout-preview/cielo') {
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

  if (import.meta.env?.DEV && pathname === '/checkout-preview/parceiro/operacao') {
    return (
      <Suspense fallback={<main role="status">Carregando prévia…</main>}>
        <PartnerSandboxOperations />
      </Suspense>
    );
  }

  if (pathname === '/admin/partner-checkout') {
    return (
      <Suspense fallback={<CheckoutLoadingSkeleton fullPage label="Abrindo a fila de pedidos" />}>
        <PartnerSandboxOperations />
      </Suspense>
    );
  }

  if (import.meta.env?.DEV && pathname === '/checkout-preview/parceiro') {
    return (
      <Suspense fallback={<main role="status">Carregando prévia…</main>}>
        <PartnerSandboxCheckout />
      </Suspense>
    );
  }

  if (pathname === '/checkout/imobsys') {
    return (
      <Suspense fallback={<CheckoutLoadingSkeleton fullPage label="Preparando o checkout" />}>
        <PartnerSandboxCheckout />
      </Suspense>
    );
  }

  if (legalSlug) {
    return <LegalDocumentPage slug={legalSlug} />;
  }
  if (pathname === '/auth/confirm') {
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

  if (existingReservationCode) {
    return (
      <Suspense
        fallback={<CheckoutLoadingSkeleton fullPage label="Consultando os dados da reserva" />}
      >
        <ExistingReservationCheckout code={existingReservationCode} />
      </Suspense>
    );
  }

  if (checkoutResumeReference) {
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
          <CheckoutResumeEntry reference={checkoutResumeReference} />
        </Suspense>
      </>
    );
  }

  if (
    normalizedPathname !== '/' &&
    normalizedPathname !== NEW_CHECKOUT_PATH &&
    normalizedPathname !== '/condominios' &&
    normalizedPathname !== '/s/homes' &&
    normalizedPathname !== '/design-system' &&
    !legalSlug &&
    normalizedPathname !== '/auth/confirm' &&
    !isPropertyPath &&
    !isReservationPath &&
    !isCheckoutPath &&
    !isLocalizedCatalogPath &&
    !(checkoutPreviewAllowed && normalizedPathname === '/checkout-preview/cielo')
  ) {
    return <NotFoundPage />;
  }

  return (
    <>
      <MarketplaceApp initialAuthCallbackError={initialAuthCallbackError} />
      <MeasurementPreferences />
    </>
  );
}
