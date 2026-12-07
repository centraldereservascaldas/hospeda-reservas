import React, { useState } from 'react';
import { ArrowRight, ShieldCheck } from 'lucide-react';

export const RecoveryLinkConfirmationPage: React.FC = () => {
  const params = new URLSearchParams(window.location.search);
  const token = params.get('token');
  const email = params.get('email');
  const isRecoveryLink = Boolean(token && email);
  const [error, setError] = useState('');

  const handleContinue = () => {
    if (!token || !email || !isRecoveryLink) {
      setError('Este link não é válido. Solicite um novo e-mail de recuperação.');
      return;
    }

    window.sessionStorage.setItem(
      'hospeda_password_reset',
      JSON.stringify({ token, email }),
    );
    window.location.replace(`${window.location.origin}/?conta=entrar#type=recovery`);
  };

  const hasValidLink = isRecoveryLink;

  return (
    <main className="flex min-h-screen items-center justify-center bg-[#f7f4ee] px-4 py-10 text-neutral-900">
      <section className="w-full max-w-md rounded-3xl border border-white/80 bg-white/85 p-7 text-center shadow-[0_24px_80px_-24px_rgba(15,23,42,0.28)] backdrop-blur-2xl sm:p-9">
        <div className="mx-auto flex h-14 w-14 items-center justify-center rounded-2xl border border-orange-200 bg-orange-50 text-orange-700">
          <ShieldCheck className="h-7 w-7" aria-hidden="true" />
        </div>
        <p className="mt-5 text-sm font-semibold text-orange-700">Central de Reservas Caldas Novas</p>
        <h1 className="mt-2 text-2xl font-black">Redefinir senha</h1>

        {error ? (
          <p role="alert" className="mt-4 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{error}</p>
        ) : (
          <p className="mt-3 text-sm leading-6 text-neutral-600">
            {hasValidLink
              ? 'Clique abaixo para confirmar que foi você quem pediu a troca de senha.'
              : 'Este link não está completo. Solicite um novo e-mail de recuperação.'}
          </p>
        )}

        {hasValidLink && !error && (
          <button
            type="button"
            onClick={() => void handleContinue()}
            className="liquid-glass-accent mt-6 flex w-full items-center justify-center gap-2 rounded-xl px-5 py-3.5 text-sm font-extrabold text-white disabled:cursor-wait disabled:opacity-60"
          >
            Continuar para redefinir senha
            <ArrowRight className="h-4 w-4" aria-hidden="true" />
          </button>
        )}

        <a href="/" className="mt-5 inline-block text-sm font-semibold text-neutral-600 underline underline-offset-4 hover:text-neutral-900">
          Voltar ao site
        </a>
      </section>
    </main>
  );
};
