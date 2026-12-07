import React, { useEffect, useRef, useState } from 'react';
import type { RefObject } from 'react';
import { X, LogIn, UserPlus, ShieldCheck, ArrowLeft } from 'lucide-react';
import { apiFetch, ensureCsrfCookie } from '../../services/apiFetch';
import type { AccountSession } from '../../hooks/useAccountSession';
import { crcnBackendApi } from '../../services/crcnBackendApi';
import { useDialogFocus } from '../useDialogFocus';
import { FormField } from '../FormField';

interface GuestAccountModalProps {
  isOpen: boolean;
  initialMode: 'login' | 'signup' | 'recovery';
  onClose: () => void;
  returnFocusRef?: RefObject<HTMLElement | null>;
  onSessionChange?: (session: AccountSession | null) => void;
}

function getAccountErrorMessage(error: unknown): string {
  const message = error instanceof Error ? error.message.toLowerCase() : '';

  if (message.includes('invalid login credentials')) {
    return 'E-mail ou senha incorretos. Confira os dados e tente novamente.';
  }
  if (message.includes('user already registered') || message.includes('already been registered')) {
    return 'Já existe uma conta com este e-mail. Entre ou recupere sua senha.';
  }
  if (message.includes('email not confirmed')) {
    return 'Confirme seu e-mail pelo link que enviamos antes de entrar.';
  }

  return 'Não foi possível acessar sua conta agora. Confira os dados e tente novamente.';
}

export const GuestAccountModal: React.FC<GuestAccountModalProps> = ({
  isOpen,
  initialMode,
  onClose,
  returnFocusRef,
  onSessionChange,
}) => {
  const closeButtonRef = useRef<HTMLButtonElement>(null);
  const contentRef = useRef<HTMLDivElement>(null);
  const dialogRef = useDialogFocus(isOpen, onClose, {
    initialFocusRef: closeButtonRef,
    returnFocusRef,
  });
  const [mode, setMode] = useState<'login' | 'signup' | 'forgot' | 'recovery' | 'confirm'>(initialMode);
  const [fullName, setFullName] = useState('');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [session, setSession] = useState<AccountSession | null>(null);
  const [busy, setBusy] = useState(false);
  const [syncing, setSyncing] = useState(false);
  const [synced, setSynced] = useState(false);
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');
  const [recoveryComplete, setRecoveryComplete] = useState(false);

  useEffect(() => {
    if (!isOpen) return;
    setMode(initialMode);
    setError('');
    setMessage('');
    setRecoveryComplete(false);
    setPassword('');
  }, [isOpen, initialMode]);

  useEffect(() => {
    if (isOpen) contentRef.current?.scrollTo({ top: 0 });
  }, [isOpen, mode]);

  const syncSession = async (activeSession: AccountSession) => {
    setSession(activeSession);
    setEmail(activeSession.user.email || '');
    setFullName(activeSession.user.name);
    onSessionChange?.(activeSession);
    setSyncing(true);
    setSynced(false);
    setError('');
    try {
      const result = await crcnBackendApi.syncStaysGuest();
      if (!result?.success) throw new Error('Não foi possível conectar sua conta.');
      setSynced(true);
      setMessage('Conta conectada. Você já pode continuar usando o site.');
    } catch {
      setError('Não foi possível conectar sua conta agora. Tente novamente.');
    } finally {
      setSyncing(false);
    }
  };

  useEffect(() => {
    if (!isOpen || !session || !synced || syncing || error) return;
    const closeTimer = window.setTimeout(onClose, 3000);
    return () => window.clearTimeout(closeTimer);
  }, [isOpen, session, synced, syncing, error, onClose]);

  if (!isOpen) return null;

  const handleSubmit = async (event: React.FormEvent) => {
    event.preventDefault();
    setBusy(true);
    setError('');
    setMessage('');
    try {
      const normalizedEmail = email.trim().toLowerCase();
      if (mode === 'forgot' || mode === 'confirm') {
        await ensureCsrfCookie();
        const response = await apiFetch(mode === 'confirm' ? '/api/auth/request-verification' : '/api/auth/forgot-password', {
          method: 'POST', headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ email: normalizedEmail }),
        });
        const result = await response.json();
        if (!response.ok) throw new Error(result.message);
        setMessage(result.message);
      } else if (mode === 'recovery') {
        if (password.length < 8)
          throw new Error('A nova senha precisa ter pelo menos 8 caracteres.');
        const storedReset = window.sessionStorage.getItem('hospeda_password_reset');
        let resetCredentials: { token?: string; email?: string } = {};
        try {
          resetCredentials = storedReset ? JSON.parse(storedReset) : {};
        } catch {
          resetCredentials = {};
        }
        const { token, email: resetEmail } = resetCredentials;
        if (!token || !resetEmail) throw new Error('Este link expirou ou não é válido. Solicite outro.');
        await ensureCsrfCookie();
        const response = await apiFetch('/api/auth/reset-password', {
          method: 'POST', headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ email: resetEmail, token, password, password_confirmation: password }),
        });
        const result = await response.json();
        if (!response.ok) throw new Error(result.message);
        window.sessionStorage.removeItem('hospeda_password_reset');
        setPassword('');
        setRecoveryComplete(true);
        window.history.replaceState({}, '', '/');
        setMessage(result.message);
      } else if (mode === 'signup') {
        if (fullName.trim().split(/\s+/).filter(Boolean).length < 2)
          throw new Error('Informe seu nome completo.');
        if (password.length < 8) throw new Error('A senha precisa ter pelo menos 8 caracteres.');
        await ensureCsrfCookie();
        const response = await apiFetch('/api/auth/register', {
          method: 'POST', headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ name: fullName.trim(), email: normalizedEmail, password, password_confirmation: password }),
        });
        const result = await response.json();
        if (!response.ok) throw new Error(result.message);
        localStorage.setItem('hospeda_pending_email_confirmation', 'true');
        setPassword('');
        setMode('login');
        setMessage(result.message);
      } else {
        await ensureCsrfCookie();
        const response = await apiFetch('/api/auth/login', {
          method: 'POST', headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ email: normalizedEmail, password }),
        });
        const result = await response.json();
        if (!response.ok || !result.user) throw new Error(result.message);
        await syncSession({ user: result.user });
      }
      setPassword('');
    } catch (submitError) {
      setError(getAccountErrorMessage(submitError));
    } finally {
      setBusy(false);
    }
  };

  const handleSignOut = async () => {
    try {
      const response = await apiFetch('/api/auth/logout', { method: 'POST' });
      if (!response.ok) throw new Error();
    } catch {
      setError('Não foi possível encerrar a sessão. Tente novamente.');
      return;
    }
    onSessionChange?.(null);
    setSession(null);
    setSynced(false);
    setSyncing(false);
    setFullName('');
    setEmail('');
    setPassword('');
    setMode('login');
    setError('');
    setMessage('');
  };

  return (
    <div
      className="fixed inset-0 z-[110] flex items-center justify-center overflow-y-auto bg-slate-900/10 p-4 backdrop-blur-[3px]"
      style={{
        paddingTop: 'max(1rem, env(safe-area-inset-top, 0px))',
        paddingRight: 'max(1rem, env(safe-area-inset-right, 0px))',
        paddingBottom: 'max(1rem, env(safe-area-inset-bottom, 0px))',
        paddingLeft: 'max(1rem, env(safe-area-inset-left, 0px))',
      }}
    >
      <section
        ref={dialogRef}
        data-dialog-focus-root
        tabIndex={-1}
        role="dialog"
        aria-modal="true"
        aria-labelledby="guest-account-title"
        className="liquid-glass-card my-auto flex w-full max-w-md flex-col overflow-hidden rounded-3xl border border-white/80 !bg-white/55 shadow-[0_24px_80px_-20px_rgba(15,23,42,0.3)] backdrop-blur-2xl"
        style={{
          maxHeight:
            'calc(100dvh - max(1rem, env(safe-area-inset-top, 0px)) - max(1rem, env(safe-area-inset-bottom, 0px)))',
        }}
      >
        <div className="liquid-glass-accent flex shrink-0 items-center justify-between border-b border-white/40 px-6 py-5 text-white">
          <div>
            <p className="text-[11px] font-semibold text-white/85 sm:text-xs">
              Central de Reservas Caldas Novas
            </p>
            <h2 id="guest-account-title" className="mt-1 text-xl font-black">
              Minha conta
            </h2>
          </div>
          <button
            ref={closeButtonRef}
            type="button"
            aria-label="Fechar janela da conta"
            onClick={onClose}
            className="flex h-11 w-11 shrink-0 items-center justify-center rounded-full border border-white/50 bg-white/15 transition hover:bg-white/25"
          >
            <X className="h-5 w-5" />
          </button>
        </div>

        <div
          ref={contentRef}
          className="min-h-0 flex-1 space-y-5 overflow-y-auto overscroll-contain bg-white/35 p-6 backdrop-blur-xl [@media(max-height:400px)]:space-y-1 [@media(max-height:400px)]:p-3"
        >
          {mode === 'recovery' ? (
            <form onSubmit={handleSubmit} className="space-y-4">
              <p className="text-sm text-neutral-600">
                Digite sua nova senha para concluir a recuperação da conta.
              </p>
              {!recoveryComplete && (
                <FormField
                  label="Nova senha"
                  id="account-modal-password"
                  required
                  hint="Use pelo menos 8 caracteres."
                >
                  <input
                    id="account-modal-password"
                    type="password"
                    autoComplete="new-password"
                    required
                    minLength={8}
                    value={password}
                    onChange={(event) => setPassword(event.target.value)}
                    className="mt-1.5 w-full rounded-xl border border-white/90 bg-white/90 px-4 py-3 text-sm text-neutral-950 shadow-[inset_0_1px_3px_rgba(15,23,42,0.08),0_2px_8px_rgba(15,23,42,0.05)] outline-none backdrop-blur-md transition placeholder:text-neutral-500 focus:border-orange-500 focus:ring-2 focus:ring-orange-500/25"
                  />
                </FormField>
              )}
              {error && (
                <p role="alert" className="text-sm font-semibold text-red-700">
                  {error}
                </p>
              )}
              {message && (
                <p
                  role="status"
                  className="rounded-xl border border-emerald-200 bg-emerald-50 px-3 py-2.5 text-sm text-emerald-900"
                >
                  {message}
                </p>
              )}
              {recoveryComplete ? (
                <button
                  type="button"
                  onClick={onClose}
                  className="liquid-glass-accent w-full rounded-xl px-4 py-3.5 text-sm font-extrabold text-white"
                >
                  Concluir
                </button>
              ) : (
                <button
                  type="submit"
                  disabled={busy}
                  className="liquid-glass-accent w-full rounded-xl px-4 py-3.5 text-sm font-extrabold text-white disabled:opacity-60"
                >
                  {busy ? 'Salvando…' : 'Alterar senha'}
                </button>
              )}
            </form>
          ) : session ? (
            <div className="space-y-4">
              <div className="rounded-2xl border border-emerald-200 bg-emerald-50/80 p-4">
                <div className="flex items-center gap-2 text-sm font-bold text-emerald-900">
                  <ShieldCheck className="h-5 w-5" /> Conta conectada
                </div>
                <p className="mt-2 font-bold text-neutral-900">{fullName || 'Hóspede'}</p>
                <p className="text-sm text-neutral-600">{email}</p>
                <p role="status" className="mt-3 text-xs text-emerald-900">
                  {syncing
                    ? 'Conectando sua conta…'
                    : synced
                      ? 'Você já pode continuar usando o site.'
                      : 'Conta conectada.'}
                </p>
              </div>
              {error && (
                <p role="alert" className="text-sm font-semibold text-red-700">
                  {error}
                </p>
              )}
              <div className="flex items-center justify-between">
                <button
                  type="button"
                  onClick={() => void handleSignOut()}
                  className="text-sm font-bold text-neutral-600 underline underline-offset-4 hover:text-neutral-900"
                >
                  Sair da conta
                </button>
                {synced && !syncing && (
                  <span role="status" className="text-xs font-medium text-neutral-500">
                    Fechando automaticamente…
                  </span>
                )}
              </div>
            </div>
          ) : (
            <>
              <div className="grid grid-cols-2 gap-2 rounded-2xl border border-white/75 bg-white/30 p-1.5 text-sm font-bold shadow-inner backdrop-blur-xl">
                <button
                  type="button"
                  onClick={() => {
                    setMode('login');
                    setError('');
                    setMessage('');
                  }}
                  className={`flex min-h-11 items-center justify-center gap-1 rounded-xl px-1.5 py-2.5 transition ${mode === 'login' ? 'bg-white text-orange-700 shadow-sm' : 'text-neutral-500 hover:text-neutral-800'}`}
                >
                  <LogIn className="h-4 w-4" /> Entrar
                </button>
                <button
                  type="button"
                  onClick={() => {
                    setMode('signup');
                    setError('');
                    setMessage('');
                  }}
                  className={`flex min-h-11 items-center justify-center gap-1 rounded-xl px-1.5 py-2.5 transition ${mode === 'signup' ? 'bg-white text-orange-700 shadow-sm' : 'text-neutral-500 hover:text-neutral-800'}`}
                >
                  <UserPlus className="h-4 w-4" /> Criar conta
                </button>
              </div>
              {(mode === 'forgot' || mode === 'confirm') && (
                <button
                  type="button"
                  onClick={() => {
                    setMode('login');
                    setError('');
                    setMessage('');
                  }}
                  className="flex min-h-11 items-center gap-2 text-sm font-semibold text-neutral-600 hover:text-orange-700"
                >
                  <ArrowLeft className="h-4 w-4" /> Voltar para entrar
                </button>
              )}
              <form onSubmit={handleSubmit} className="space-y-4">
                {mode === 'signup' && (
                  <FormField label="Nome completo" id="account-modal-name" required>
                    <input
                      id="account-modal-name"
                      autoComplete="name"
                      required
                      minLength={3}
                      value={fullName}
                      onChange={(event) => setFullName(event.target.value)}
                      className="mt-1.5 w-full rounded-xl border border-white/90 bg-white/90 px-4 py-3 text-sm text-neutral-950 shadow-[inset_0_1px_3px_rgba(15,23,42,0.08),0_2px_8px_rgba(15,23,42,0.05)] outline-none backdrop-blur-md transition placeholder:text-neutral-500 focus:border-orange-500 focus:ring-2 focus:ring-orange-500/25"
                    />
                  </FormField>
                )}
                <FormField label="E-mail" id="account-modal-email" required>
                  <input
                    id="account-modal-email"
                    type="email"
                    autoComplete="email"
                    required
                    value={email}
                    onChange={(event) => setEmail(event.target.value)}
                    className="mt-1.5 w-full rounded-xl border border-white/90 bg-white/90 px-4 py-3 text-sm text-neutral-950 shadow-[inset_0_1px_3px_rgba(15,23,42,0.08),0_2px_8px_rgba(15,23,42,0.05)] outline-none backdrop-blur-md transition placeholder:text-neutral-500 focus:border-orange-500 focus:ring-2 focus:ring-orange-500/25"
                  />
                </FormField>
                {mode !== 'forgot' && mode !== 'confirm' && (
                  <FormField
                    label="Senha"
                    id="account-modal-password"
                    required
                    hint={mode === 'signup' ? 'Use pelo menos 8 caracteres.' : undefined}
                  >
                    <input
                      id="account-modal-password"
                      type="password"
                      autoComplete={mode === 'signup' ? 'new-password' : 'current-password'}
                      required
                      minLength={mode === 'signup' ? 8 : 1}
                      value={password}
                      onChange={(event) => setPassword(event.target.value)}
                      className="mt-1.5 w-full rounded-xl border border-white/90 bg-white/90 px-4 py-3 text-sm text-neutral-950 shadow-[inset_0_1px_3px_rgba(15,23,42,0.08),0_2px_8px_rgba(15,23,42,0.05)] outline-none backdrop-blur-md transition placeholder:text-neutral-500 focus:border-orange-500 focus:ring-2 focus:ring-orange-500/25"
                    />
                  </FormField>
                )}
                {error && (
                  <p role="alert" className="text-sm font-semibold text-red-700">
                    {error}
                  </p>
                )}
                {message && (
                  <p
                    role="status"
                    className="rounded-xl border border-emerald-200 bg-emerald-50 px-3 py-2.5 text-sm text-emerald-900"
                  >
                    {message}
                  </p>
                )}
                <button
                  type="submit"
                  disabled={busy}
                  className="liquid-glass-accent w-full rounded-xl px-4 py-3.5 text-sm font-extrabold text-white transition hover:brightness-105 disabled:cursor-wait disabled:opacity-60"
                >
                  {busy
                    ? 'Aguarde…'
                    : mode === 'signup'
                      ? 'Criar conta'
                      : mode === 'confirm'
                        ? 'Enviar e-mail de confirmação'
                        : mode === 'forgot'
                        ? 'Enviar link de recuperação'
                        : 'Entrar'}
                </button>
              </form>
              {mode === 'login' && (
                <button
                  type="button"
                  onClick={() => {
                    setMode('forgot');
                    setError('');
                    setMessage('');
                  }}
                  className="flex min-h-11 w-full items-center justify-center text-center text-sm font-semibold text-orange-700 underline underline-offset-4 hover:text-orange-900"
                >
                  Esqueci minha senha
                </button>
              )}
              {mode === 'login' && (
                <button
                  type="button"
                  onClick={() => { setMode('confirm'); setError(''); setMessage(''); setPassword(''); }}
                  className="flex min-h-11 w-full items-center justify-center text-center text-sm font-semibold text-orange-700 underline underline-offset-4 hover:text-orange-900"
                >
                  Reenviar e-mail de confirmação
                </button>
              )}
              <p className="text-center text-xs text-neutral-500">
                Sua senha é protegida e usada somente para acessar sua conta.
              </p>
            </>
          )}
        </div>
      </section>
    </div>
  );
};
