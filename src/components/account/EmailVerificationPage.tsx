import { useState, type FormEvent } from 'react';
import { CheckCircle2, MailCheck } from 'lucide-react';
import { apiFetch } from '../../services/apiFetch';

export default function EmailVerificationPage() {
  const success = new URLSearchParams(window.location.search).get('status') === 'success';
  const [email, setEmail] = useState('');
  const [message, setMessage] = useState('');
  const [busy, setBusy] = useState(false);

  async function resend(event: FormEvent) {
    event.preventDefault();
    setBusy(true);
    setMessage('');
    try {
      const response = await apiFetch('/api/auth/request-verification', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({ email: email.trim().toLowerCase() }),
      });
      const result = await response.json();
      if (!response.ok) throw new Error();
      setMessage(result.message);
    } catch {
      setMessage('Não foi possível solicitar um novo link. Tente novamente.');
    } finally {
      setBusy(false);
    }
  }

  return (
    <main className="min-h-screen bg-[#f7f4ee] px-5 py-10 text-neutral-900 sm:py-16">
      <div className="mx-auto max-w-xl">
        <a href="/" className="text-sm font-extrabold tracking-tight text-neutral-900">Central de Reservas <span className="text-orange-700">Caldas Novas</span></a>
        <section className="mt-10 rounded-3xl border border-orange-100 bg-white p-7 shadow-xl shadow-orange-950/5 sm:p-12">
          <div className="mb-7 flex h-16 w-16 items-center justify-center rounded-2xl bg-orange-50 text-orange-700">
            {success ? <CheckCircle2 size={30} aria-hidden="true" /> : <MailCheck size={30} aria-hidden="true" />}
          </div>
          <p className="text-sm font-bold text-orange-700">Sua conta na Central</p>
          <h1 className="mt-3 text-3xl font-black tracking-tight sm:text-4xl">{success ? 'E-mail confirmado!' : 'Vamos confirmar seu e-mail'}</h1>
          <p className="mt-4 leading-7 text-neutral-600">{success ? 'Sua conta está pronta. Entre para continuar sua jornada com a gente.' : 'Este link expirou ou não é válido. Informe seu e-mail para receber um novo link de confirmação.'}</p>
          {success ? (
            <a href="/afiliados" className="mt-8 inline-flex rounded-xl bg-orange-600 px-6 py-3.5 font-bold text-white hover:bg-orange-700">Acessar o portal</a>
          ) : (
            <form onSubmit={resend} className="mt-8 space-y-4">
              <label htmlFor="verification-email" className="block text-sm font-bold">E-mail da conta</label>
              <input id="verification-email" type="email" required autoComplete="email" value={email} onChange={(event) => setEmail(event.target.value)} className="w-full rounded-xl border border-neutral-300 px-4 py-3 outline-none focus:border-orange-600 focus:ring-2 focus:ring-orange-200" />
              <button type="submit" disabled={busy} className="w-full rounded-xl bg-orange-600 px-6 py-3.5 font-bold text-white hover:bg-orange-700 disabled:opacity-60">{busy ? 'Enviando…' : 'Enviar novo link'}</button>
              {message && <p role="status" className="text-sm leading-6 text-neutral-700">{message}</p>}
            </form>
          )}
        </section>
        <a href="/" className="mt-7 inline-block text-sm font-semibold text-neutral-600 underline underline-offset-4">Voltar ao site</a>
      </div>
    </main>
  );
}
