import { lazy, Suspense, useState, type FormEvent } from 'react';
import {
  Building2,
  CalendarDays,
  ClipboardList,
  Gauge,
  Handshake,
  ShieldCheck,
  Star,
  Users,
  Wallet,
} from 'lucide-react';
import { Button } from '../Button';
import { LogoCRCN } from '../LogoCRCN';
import { InlineNotice } from '../InlineNotice';
import { adminWrite, AdminRequestError, useAdminQuery } from './adminData';
import { AdminState, field, labelClass } from './AdminUi';
import { AdminFinance, AdminReservations } from './AdminFinance';
import { AdminInventory } from './AdminInventory';
import { AdminAudit, AdminAffiliates, AdminOwners, AdminTeam } from './AdminPeople';
import { AdminOverview, AdminReviews } from './AdminGrowth';

const OwnerAccessAdmin = lazy(() =>
  import('../owner/OwnerAccessAdminView').then((module) => ({
    default: module.OwnerAccessAdminView,
  })),
);

const navigation = [
  { key: '', label: 'Visão geral', icon: Gauge },
  { key: 'propriedades', label: 'Propriedades', icon: Building2 },
  { key: 'reservas', label: 'Reservas', icon: CalendarDays },
  { key: 'financeiro', label: 'Financeiro', icon: Wallet },
  { key: 'afiliados', label: 'Afiliados', icon: Handshake },
  { key: 'proprietarios', label: 'Proprietários', icon: Users },
  { key: 'avaliacoes', label: 'Avaliações', icon: Star },
  { key: 'equipe', label: 'Equipe e perfis', icon: ShieldCheck },
  { key: 'auditoria', label: 'Auditoria', icon: ClipboardList },
] as const;

interface AdminSession {
  user: { name: string; identityId: string };
  profile: { name: string; permissions: string[]; legacyAdmin: boolean; legacyReviewer: boolean };
}

function publicSite() {
  const value = document.querySelector<HTMLMetaElement>('meta[name="public-site-origin"]')?.content;
  if (!value) return window.location.origin;
  try {
    const url = new URL(value);
    return url.protocol === 'https:' || url.protocol === 'http:'
      ? url.origin
      : window.location.origin;
  } catch {
    return window.location.origin;
  }
}

function AdminLogin({ onLogin }: { onLogin: () => void }) {
  const [status, setStatus] = useState<{ busy: boolean; message: string }>({
    busy: false,
    message: '',
  });
  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const values = new FormData(event.currentTarget);
    setStatus({ busy: true, message: '' });
    try {
      await adminWrite('/api/auth/login', 'POST', {
        email: values.get('email'),
        password: values.get('password'),
      });
      onLogin();
    } catch (error) {
      setStatus({
        busy: false,
        message: error instanceof Error ? error.message : 'Não foi possível acessar o painel.',
      });
    }
  }

  return (
    <main className="grid flex-1 place-items-center px-4 py-12">
      <form
        onSubmit={(event) => void submit(event)}
        className="grid w-full max-w-md gap-5 rounded-3xl border border-neutral-200 bg-white p-6 shadow-sm sm:p-8"
      >
        <div>
          <h1 className="text-2xl font-extrabold tracking-tight">Acesso da equipe</h1>
          <p className="mt-1 text-sm text-neutral-600">
            Entre com a conta que você usa no Hospeda Reservas.
          </p>
        </div>
        <label className={labelClass}>
          E-mail
          <input name="email" type="email" autoComplete="username" className={field} required />
        </label>
        <label className={labelClass}>
          Senha
          <input
            name="password"
            type="password"
            autoComplete="current-password"
            className={field}
            required
          />
        </label>
        {status.message && (
          <InlineNotice variant="error" role="alert">
            {status.message}
          </InlineNotice>
        )}
        <Button type="submit" loading={status.busy}>
          Entrar no painel
        </Button>
        <a
          href={publicSite() + '/?conta=entrar'}
          className="text-sm font-semibold text-orange-800 underline underline-offset-2"
        >
          Recuperar acesso pelo site
        </a>
      </form>
    </main>
  );
}

export default function AdminWorkspace({ section }: { section: string }) {
  const [revision, setRevision] = useState(0);
  const [actionError, setActionError] = useState('');
  const session = useAdminQuery<AdminSession>('/api/admin/session', revision);
  const info = session?.data;
  const permissions = info?.profile.permissions ?? [];
  const has = (key: string) => permissions.includes(key);
  const signedOut = session?.error instanceof AdminRequestError && session.error.status === 401;
  const active = navigation.find((item) => item.key === section);

  function refresh() {
    setRevision((value) => value + 1);
  }

  async function logout() {
    try {
      await adminWrite('/api/auth/logout', 'POST', {});
      refresh();
    } catch (error) {
      setActionError(
        error instanceof Error ? error.message : 'Não foi possível encerrar a sessão.',
      );
    }
  }

  return (
    <div className="flex min-h-screen flex-col bg-neutral-50 text-neutral-950">
      <header className="border-b border-neutral-200 bg-white">
        <div className="mx-auto flex max-w-screen-2xl flex-wrap items-center justify-between gap-3 px-4 py-3 sm:px-6">
          <a
            href="/admin"
            aria-label="Visão geral do painel"
            className="flex items-center gap-3 rounded-xl"
          >
            <LogoCRCN size="sm" variant="light" />
            <span className="hidden border-l border-neutral-200 pl-3 text-sm font-bold text-neutral-700 sm:block">
              Painel administrativo
            </span>
          </a>
          {info ? (
            <div className="flex items-center gap-3">
              <div className="text-right text-xs">
                <strong className="block text-sm">{info.user.name}</strong>
                {info.profile.name}
              </div>
              <Button size="small" variant="secondary" onClick={() => void logout()}>
                Sair
              </Button>
            </div>
          ) : (
            <a href={publicSite() + '/'} className="text-sm font-bold text-orange-800">
              Voltar ao site
            </a>
          )}
        </div>
      </header>
      {actionError && (
        <InlineNotice variant="error" role="alert">
          {actionError}
        </InlineNotice>
      )}
      {signedOut && <AdminLogin onLogin={refresh} />}
      {!session && <AdminState loading="Consultando acesso…" />}
      {session?.error && !signedOut && (
        <main className="mx-auto max-w-md py-10">
          <h1 className="px-4 text-2xl font-extrabold">Painel administrativo</h1>
          <AdminState error={session.error} />
          <div className="flex gap-2 px-4">
            <Button variant="secondary" onClick={refresh}>
              Tentar novamente
            </Button>
            <Button variant="quiet" onClick={() => void logout()}>
              Entrar com outra conta
            </Button>
          </div>
        </main>
      )}
      {info && (
        <div className="mx-auto grid w-full max-w-screen-2xl flex-1 md:grid-cols-[13rem_minmax(0,1fr)]">
          <nav
            aria-label="Módulos administrativos"
            className="flex flex-wrap content-start gap-1 border-b border-neutral-200 bg-white px-3 py-3 md:flex-col md:border-r md:border-b-0 md:py-5"
          >
            {navigation
              .filter((item) => item.key === '' || has(item.key))
              .map(({ key, label, icon: Icon }) => (
                <a
                  key={key}
                  aria-current={section === key ? 'page' : undefined}
                  href={key ? '/admin/' + key : '/admin'}
                  className={
                    'flex min-h-11 items-center gap-2 rounded-xl px-3 text-sm font-bold ' +
                    (section === key
                      ? 'bg-orange-50 text-orange-800'
                      : 'text-neutral-800 hover:bg-neutral-100')
                  }
                >
                  <Icon aria-hidden="true" size={16} />
                  {label}
                </a>
              ))}
          </nav>
          <main
            id="admin-content"
            className="grid min-w-0 content-start gap-5 px-4 py-5 sm:px-7 sm:py-7"
          >
            {!active || (section !== '' && !has(section)) ? (
              <AdminState error={new Error('Seu perfil não tem acesso a este módulo.')} />
            ) : section === 'financeiro' ? (
              <AdminFinance canViewReservations={has('reservas')} />
            ) : section === 'reservas' ? (
              <AdminReservations />
            ) : section === 'propriedades' ? (
              <AdminInventory canEdit={has('conteudo')} canReview={has('avaliacoes')} />
            ) : section === 'afiliados' ? (
              <AdminAffiliates canOperate={info.profile.legacyAdmin} />
            ) : section === 'proprietarios' && info.profile.legacyReviewer ? (
              <Suspense fallback={<AdminState loading="Carregando proprietários…" />}>
                <OwnerAccessAdmin identityId={info.user.identityId} canManagePayments={false} />
              </Suspense>
            ) : section === 'proprietarios' ? (
              <AdminOwners />
            ) : section === 'avaliacoes' ? (
              <AdminReviews canModerate={has('moderacao')} />
            ) : section === 'equipe' ? (
              <AdminTeam />
            ) : section === 'auditoria' ? (
              <AdminAudit />
            ) : (
              <AdminOverview
                metrics={has('metricas')}
                finance={has('financeiro')}
                reviews={has('avaliacoes')}
              />
            )}
          </main>
        </div>
      )}
    </div>
  );
}
