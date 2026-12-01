import { useEffect, useState } from 'react';
import { apiFetch, ensureCsrfCookie } from '../services/apiFetch';

export type AccountModalMode = 'login' | 'signup' | 'recovery' | null;

interface AccountUser {
  id: string;
  email: string;
  name: string;
  email_verified_at: string | null;
  phone: string | null;
  user_metadata: { full_name: string; phone?: string };
}

export interface AccountSession {
  user: AccountUser;
}

interface UseAccountSessionOptions {
  initialHash: string;
  initialAuthCallbackError: string;
}

export function useAccountSession({
  initialHash,
  initialAuthCallbackError,
}: UseAccountSessionOptions) {
  const [accountSession, setAccountSession] = useState<AccountSession | null>(null);
  const [accountModalMode, setAccountModalMode] = useState<AccountModalMode>(() =>
    new URLSearchParams(window.location.search).get('conta') === 'entrar' ? 'login' : null,
  );
  const [authCallbackNotice, setAuthCallbackNotice] = useState('');

  useEffect(() => {
    if (initialAuthCallbackError) {
      setAuthCallbackNotice('Este link expirou ou não é mais válido. Solicite um novo e-mail.');
    }
    const hash = new URLSearchParams(initialHash.slice(1));
    if (hash.get('type') === 'recovery') setAccountModalMode('recovery');

    let active = true;
    void ensureCsrfCookie()
      .then(() => apiFetch('/api/auth/user', { cache: 'no-store' }))
      .then(async (response) => {
        if (!response.ok) return null;
        const result: unknown = await response.json();
        if (!result || typeof result !== 'object' || !('user' in result)) return null;
        return (result as { user: AccountUser }).user;
      })
      .then((user) => {
        if (!active || !user) return;
        setAccountSession({ user });
        const pendingConfirmation =
          localStorage.getItem('hospeda_pending_email_confirmation') === 'true';
        if (pendingConfirmation && user.email_verified_at) {
          localStorage.removeItem('hospeda_pending_email_confirmation');
          setAuthCallbackNotice('E-mail confirmado! Sua conta já está pronta para continuar.');
        }
      })
      .catch(() => {
        if (active)
          setAuthCallbackNotice('Não foi possível verificar sua sessão. Tente atualizar a página.');
      });

    return () => {
      active = false;
    };
  }, [initialAuthCallbackError, initialHash]);

  return {
    accountSession,
    setAccountSession,
    accountModalMode,
    setAccountModalMode,
    authCallbackNotice,
    setAuthCallbackNotice,
  };
}
