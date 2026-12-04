import { existingReservationCodeFromPath } from './checkoutUrl.ts';
import { NEW_CHECKOUT_PATH } from './checkoutDraft.ts';

export type AppRoute =
  | { type: 'imobsys-preview' }
  | { type: 'imobsys-property' }
  | { type: 'payment-confirmation-preview' }
  | { type: 'cielo-checkout-preview' }
  | { type: 'partner-operations-preview' }
  | { type: 'admin-partner-checkout' }
  | { type: 'partner-checkout-preview' }
  | { type: 'imobsys-checkout' }
  | { type: 'legal'; slug: 'contrato' | 'privacidade' | 'termos' | 'cancelamento' }
  | { type: 'auth-confirmation' }
  | { type: 'existing-reservation-checkout'; code: string }
  | { type: 'checkout-resume'; reference: string }
  | { type: 'not-found' }
  | { type: 'marketplace' };

export function getAppRoute(pathname: string, isDevelopment: boolean, hostname: string): AppRoute {
  const normalizedPathname = pathname.replace(/\/+$/, '') || '/';
  const checkoutResumeReference =
    /^\/checkout\/([A-Za-z0-9]{40})(?:\/(?:pagamento-confirmado|pagamento-recusado))?$/.exec(
      pathname,
    )?.[1];
  const existingReservationCode = existingReservationCodeFromPath(pathname);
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
  const checkoutPreviewAllowed = isDevelopment || ['127.0.0.1', 'localhost'].includes(hostname);

  if (isDevelopment && (normalizedPathname === '/imobsys' || normalizedPathname === '/parceiros')) {
    return { type: 'imobsys-preview' };
  }
  if (
    /^\/apartamento\/(?:imobsys|parceiro)-crcn-[1-9]\d*-[1-9]\d*(?:\/[a-z0-9-]+)?$/.test(
      normalizedPathname,
    )
  ) {
    return { type: 'imobsys-property' };
  }
  if (checkoutPreviewAllowed && pathname === '/checkout-preview/pagamento-confirmado') {
    return { type: 'payment-confirmation-preview' };
  }
  if (checkoutPreviewAllowed && pathname === '/checkout-preview/cielo') {
    return { type: 'cielo-checkout-preview' };
  }
  if (isDevelopment && pathname === '/checkout-preview/parceiro/operacao') {
    return { type: 'partner-operations-preview' };
  }
  if (pathname === '/admin/partner-checkout') {
    return { type: 'admin-partner-checkout' };
  }
  if (isDevelopment && pathname === '/checkout-preview/parceiro') {
    return { type: 'partner-checkout-preview' };
  }
  if (pathname === '/checkout/imobsys') {
    return { type: 'imobsys-checkout' };
  }
  if (legalSlug) {
    return { type: 'legal', slug: legalSlug };
  }
  if (pathname === '/auth/confirm') {
    return { type: 'auth-confirmation' };
  }
  if (existingReservationCode) {
    return { type: 'existing-reservation-checkout', code: existingReservationCode };
  }
  if (checkoutResumeReference) {
    return { type: 'checkout-resume', reference: checkoutResumeReference };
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
    return { type: 'not-found' };
  }
  return { type: 'marketplace' };
}
