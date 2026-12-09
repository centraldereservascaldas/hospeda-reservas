import { apiFetch } from '../services/apiFetch';
import { readMeasurementConsent } from './measurementConsent';

type SiteEvent = 'visit' | 'view_item' | 'reserve_click' | 'checkout_loaded';
type SiteIdentity = {
  visitor: string;
  visitorExpires: number;
  session: string;
  lastActivity: number;
};
const key = 'crcn.siteMeasurement.v1';
const sessionWindow = 30 * 60 * 1000;
const visitorWindow = 30 * 24 * 60 * 60 * 1000;
const uuidPattern = /^[\da-f]{8}-(?:[\da-f]{4}-){3}[\da-f]{12}$/i;
const pageEvents = new Set<string>();
const measuredSessions = new Set<string>();
let identity: SiteIdentity | undefined;

function acceptedPath() {
  return (
    typeof window !== 'undefined' &&
    !/^\/(?:admin|checkout-preview)(?:\/|$)/.test(window.location.pathname)
  );
}

export function clearSiteMeasurement() {
  identity = undefined;
  pageEvents.clear();
  measuredSessions.clear();
  try {
    window.localStorage.removeItem(key);
  } catch {
    // Some browser environments do not permit storage.
  }
}

function getIdentity(now: number): SiteIdentity {
  try {
    const stored = JSON.parse(window.localStorage.getItem(key) ?? 'null') as SiteIdentity | null;
    if (
      stored &&
      uuidPattern.test(stored.visitor) &&
      uuidPattern.test(stored.session) &&
      Number.isFinite(stored.visitorExpires) &&
      Number.isFinite(stored.lastActivity)
    )
      identity = stored;
  } catch {
    // In-memory reporting remains available for this page.
  }
  const previous = identity;
  const keepVisitor = previous && previous.visitorExpires > now;
  identity = {
    visitor: keepVisitor ? previous.visitor : crypto.randomUUID(),
    visitorExpires: keepVisitor ? previous.visitorExpires : now + visitorWindow,
    session:
      keepVisitor && now - previous.lastActivity >= 0 && now - previous.lastActivity < sessionWindow
        ? previous.session
        : crypto.randomUUID(),
    lastActivity: now,
  };
  try {
    window.localStorage.setItem(key, JSON.stringify(identity));
  } catch {
    // No persistent identifier is required for the current page.
  }
  return identity;
}

export function recordSiteMetric(event: SiteEvent, listingId?: string): void {
  if (!acceptedPath() || !readMeasurementConsent()?.analytics || !globalThis.crypto?.randomUUID)
    return;
  if (event !== 'visit' && (!listingId || !/^[a-zA-Z0-9_-]{1,100}$/.test(listingId))) return;
  const current = getIdentity(Date.now());

  const send = (id: string, name: SiteEvent, item?: string) =>
    apiFetch('/api/metrics/events', {
      method: 'POST',
      credentials: 'include',
      keepalive: true,
      headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
      body: JSON.stringify({
        id,
        event: name,
        visitor: current.visitor,
        session: current.session,
        ...(item ? { listingId: item } : {}),
      }),
    });

  if (!measuredSessions.has(current.session)) {
    measuredSessions.add(current.session);
    void send(current.session, 'visit')
      .then((response) => {
        if (!response.ok) measuredSessions.delete(current.session);
      })
      .catch(() => measuredSessions.delete(current.session));
  }
  if (event === 'visit') return;

  const entry = current.session + ':' + event + ':' + listingId;
  if (event === 'checkout_loaded' && pageEvents.has(entry)) return;
  if (event === 'checkout_loaded') pageEvents.add(entry);
  void send(crypto.randomUUID(), event, listingId).catch(() => {});
}
