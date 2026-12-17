import { lazy, Suspense, useState, type FormEvent } from 'react';
import { Button } from '../Button';
import { InlineNotice } from '../InlineNotice';
import { StatusBadge } from '../StatusBadge';
import { AffiliateRequests } from './AffiliateRequests';
import {
  AdminHeading,
  AdminPager,
  AdminPanel,
  AdminState,
  AdminTable,
  DetailFields,
  field,
  labelClass,
} from './AdminUi';
import {
  adminWrite,
  currency,
  localDate,
  queryPath,
  useAdminQuery,
  type AdminPage,
} from './adminData';

const AffiliateOperations = lazy(() =>
  import('../affiliate/AffiliateAdminPanel').then((module) => ({
    default: module.AffiliateAdminPanel,
  })),
);
const accountStatus: Record<string, string> = {
  approved: 'Aprovado',
  pending: 'Em análise',
  suspended: 'Suspenso',
  rejected: 'Recusado',
  paid: 'Pago',
  cancelled: 'Cancelado',
  review: 'Em revisão',
};

interface Affiliate {
  user_id: string;
  full_name: string;
  nickname?: string | null;
  status: string;
  commission_basis_points?: number | null;
  created_at?: string;
  approved_balance_cents?: number;
  paid_cents?: number;
}
interface Commission {
  id: number;
  full_name: string;
  supplier: string;
  listing_id: string | null;
  stays_reservation_id: string | null;
  order_reference: string | null;
  commission_display_status: string | null;
  status: string;
  paid_at: string | null;
  payment_reference: string | null;
  approved_amount_cents: number | null;
  calculated_amount_cents: number | null;
  commission_basis_points: number | null;
  currency: string | null;
}
interface EventEntry {
  id: number;
  actorType: string;
  actorUserId: string | null;
  type: string;
  fromStatus: string | null;
  toStatus: string | null;
  createdAt: string;
}

function CommissionHistory({ sale, back }: { sale: Commission; back: () => void }) {
  const [page, setPage] = useState(1);
  const result = useAdminQuery<{ events: EventEntry[]; hasMore: boolean }>(
    queryPath('/api/admin/commissions/' + sale.id + '/events', { page }),
  );
  return (
    <>
      <AdminHeading
        title={'Comissão ' + sale.id}
        detail={sale.full_name}
        action={
          <Button variant="secondary" onClick={back}>
            Voltar às comissões
          </Button>
        }
      />
      <AdminPanel title="Reserva e repasse">
        <DetailFields
          fields={[
            ['Reserva Stays', sale.stays_reservation_id],
            ['Acomodação', sale.listing_id],
            ['Origem', sale.supplier],
            [
              'Taxa na atribuição',
              sale.commission_basis_points === null
                ? null
                : sale.commission_basis_points / 100 + '%',
            ],
            ['Referência de repasse', sale.payment_reference],
            ['Data do repasse', localDate(sale.paid_at)],
          ]}
        />
      </AdminPanel>
      <AdminPanel title="Histórico da comissão">
        {result?.data?.events.length ? (
          <AdminTable columns={['Horário', 'Ação', 'Estado anterior', 'Novo estado', 'Autor']}>
            {result.data.events.map((row) => (
              <tr key={row.id}>
                <td>{localDate(row.createdAt)}</td>
                <td>{row.type.replace(/_/g, ' ')}</td>
                <td>{row.fromStatus ?? 'Inicial'}</td>
                <td>{row.toStatus ?? 'Sem alteração'}</td>
                <td>
                  {row.actorType === 'system' ? 'Sistema' : (row.actorUserId ?? 'Administrador')}
                </td>
              </tr>
            ))}
          </AdminTable>
        ) : (
          <AdminState
            error={result?.error}
            loading={!result ? 'Consultando histórico…' : undefined}
          />
        )}
        {result?.data && <AdminPager page={page} more={result.data.hasMore} setPage={setPage} />}
      </AdminPanel>
    </>
  );
}

export function AdminAffiliates({ canOperate }: { canOperate: boolean }) {
  const [tab, setTab] = useState(canOperate ? 'requests' : 'accounts');
  const [page, setPage] = useState(1);
  const [account, setAccount] = useState<Affiliate | null>(null);
  const [sale, setSale] = useState<Commission | null>(null);
  const [search, setSearch] = useState('');
  const accounts = useAdminQuery<{ accounts: Affiliate[]; hasMore: boolean }>(
    tab === 'accounts' || tab === 'requests'
      ? queryPath('/api/admin/' + (tab === 'accounts' ? 'affiliates' : 'affiliate-requests'), {
          page,
        })
      : null,
  );
  const sales = useAdminQuery<{ commissions: Commission[]; hasMore: boolean }>(
    tab === 'sales'
      ? queryPath('/api/admin/commissions', { page, affiliate: account?.user_id, q: search })
      : null,
  );

  if (sale) return <CommissionHistory sale={sale} back={() => setSale(null)} />;
  return (
    <>
      <AdminHeading
        title="Afiliados"
        detail="Solicitações, valores aprovados e comissões vinculadas a reservas."
      />
      <div className="flex flex-wrap gap-2" role="group" aria-label="Áreas de afiliados">
        {[
          ['accounts', 'Afiliados'],
          ['requests', 'Solicitações'],
          ['sales', 'Vendas e comissões'],
          ...(canOperate ? [['actions', 'Gestão e repasses']] : []),
        ].map(([key, title]) => (
          <Button
            key={key}
            size="small"
            aria-pressed={tab === key}
            variant={tab === key ? 'primary' : 'secondary'}
            onClick={() => {
              setTab(key);
              setPage(1);
              setSearch('');
              setAccount(null);
            }}
          >
            {title}
          </Button>
        ))}
      </div>
      {tab === 'actions' && canOperate && (
        <Suspense fallback={<AdminState loading="Consultando operação dos afiliados…" />}>
          <AffiliateOperations hideRequests />
        </Suspense>
      )}
      {tab === 'requests' && canOperate && <AffiliateRequests />}
      {(tab === 'accounts' || (tab === 'requests' && !canOperate)) && (
        <AdminPanel
          title={tab === 'requests' ? 'Solicitações aguardando análise' : 'Afiliados cadastrados'}
        >
          {accounts?.data?.accounts.length ? (
            <AdminTable
              columns={
                tab === 'requests'
                  ? ['Perfil', 'Situação', 'Solicitado em']
                  : ['Afiliado', 'Situação', 'Aprovado a repassar', 'Repasses registrados', 'Ação']
              }
            >
              {accounts.data.accounts.map((row) => (
                <tr key={row.user_id}>
                  <td className="font-bold">
                    {row.full_name}
                    {row.nickname && (
                      <small className="block text-neutral-500">@{row.nickname}</small>
                    )}
                  </td>
                  <td>
                    <StatusBadge>{accountStatus[row.status] ?? row.status}</StatusBadge>
                  </td>
                  {tab === 'requests' ? (
                    <td>{localDate(row.created_at)}</td>
                  ) : (
                    <>
                      <td>{currency((row.approved_balance_cents ?? 0) / 100)}</td>
                      <td>{currency((row.paid_cents ?? 0) / 100)}</td>
                      <td>
                        <Button
                          size="small"
                          variant="secondary"
                          onClick={() => {
                            setAccount(row);
                            setTab('sales');
                            setPage(1);
                          }}
                        >
                          Ver vendas
                        </Button>
                      </td>
                    </>
                  )}
                </tr>
              ))}
            </AdminTable>
          ) : (
            <AdminState
              error={accounts?.error}
              loading={!accounts ? 'Consultando afiliados…' : undefined}
            />
          )}
          {accounts?.data && (
            <AdminPager page={page} more={accounts.data.hasMore} setPage={setPage} />
          )}
        </AdminPanel>
      )}
      {tab === 'sales' && (
        <AdminPanel
          title={account ? 'Vendas de ' + account.full_name : 'Vendas atribuídas'}
          action={
            account && (
              <Button
                size="small"
                variant="secondary"
                onClick={() => {
                  setAccount(null);
                  setSearch('');
                  setPage(1);
                }}
              >
                Todos os afiliados
              </Button>
            )
          }
        >
          <form
            className="flex flex-wrap items-end gap-3 p-4"
            onSubmit={(event) => {
              event.preventDefault();
              setSearch(String(new FormData(event.currentTarget).get('q') ?? '').trim());
              setPage(1);
            }}
          >
            <label className={labelClass}>
              Buscar venda
              <input
                name="q"
                defaultValue={search}
                maxLength={100}
                className={field}
                placeholder="Reserva, pedido ou afiliado"
              />
            </label>
            <Button type="submit">Buscar</Button>
          </form>
          {sales?.data?.commissions.length ? (
            <AdminTable
              columns={['Afiliado', 'Reserva', 'Origem', 'Situação', 'Comissão', 'Auditoria']}
            >
              {sales.data.commissions.map((row) => {
                const status = row.commission_display_status ?? row.status;
                const value =
                  status === 'approved' || status === 'paid'
                    ? row.approved_amount_cents
                    : status === 'pending'
                      ? row.calculated_amount_cents
                      : null;
                return (
                  <tr key={row.id}>
                    <td className="font-bold">{row.full_name}</td>
                    <td>{row.stays_reservation_id ?? 'Sem referência'}</td>
                    <td>{row.supplier === 'stays' ? 'Stays' : 'ImobSys'}</td>
                    <td>
                      <StatusBadge>{accountStatus[status] ?? status}</StatusBadge>
                    </td>
                    <td>
                      {value === null || !row.currency
                        ? 'Indisponível'
                        : currency(value / 100, row.currency)}
                      {value !== null && status === 'pending' && (
                        <span className="block text-xs text-neutral-500">Estimativa</span>
                      )}
                    </td>
                    <td>
                      <Button size="small" variant="secondary" onClick={() => setSale(row)}>
                        Ver histórico
                      </Button>
                    </td>
                  </tr>
                );
              })}
            </AdminTable>
          ) : (
            <AdminState
              error={sales?.error}
              loading={!sales ? 'Consultando comissões…' : undefined}
            />
          )}
          {sales?.data && <AdminPager page={page} more={sales.data.hasMore} setPage={setPage} />}
        </AdminPanel>
      )}
    </>
  );
}

type Profile = { id: number; name: string; permissions: string[] };
interface TeamData {
  profiles: Profile[];
  presets: Record<string, string[]>;
  permissions: Record<string, string>;
  members: { name: string; email: string; profile_id: number }[];
}

function ProfileForm({
  data,
  profile,
  refresh,
}: {
  data: TeamData;
  profile: Profile | null;
  refresh: () => void;
}) {
  const [permissions, setPermissions] = useState(profile?.permissions ?? []);
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState(false);
  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setNotice('');
    setBusy(true);
    try {
      const values = new FormData(event.currentTarget);
      await adminWrite(
        profile ? '/api/admin/profiles/' + profile.id : '/api/admin/profiles',
        profile ? 'PUT' : 'POST',
        {
          name: values.get('name'),
          permissions,
        },
      );
      refresh();
    } catch (error) {
      setNotice(error instanceof Error ? error.message : 'Não foi possível salvar o perfil.');
    } finally {
      setBusy(false);
    }
  }

  return (
    <form className="grid gap-4 p-4" onSubmit={(event) => void submit(event)}>
      <label className={labelClass}>
        Nome do perfil
        <input name="name" className={field} defaultValue={profile?.name} maxLength={80} required />
      </label>
      <label className={labelClass}>
        Modelo de acesso
        <select
          className={field}
          defaultValue=""
          onChange={(event) => setPermissions(data.presets[event.target.value] ?? [])}
        >
          <option value="">Personalizado</option>
          {Object.keys(data.presets).map((name) => (
            <option key={name}>{name}</option>
          ))}
        </select>
      </label>
      <fieldset className="grid gap-2 sm:grid-cols-2">
        <legend className="mb-2 text-sm font-bold">Permissões do perfil</legend>
        {Object.entries(data.permissions).map(([key, name]) => (
          <label key={key} className="flex min-h-10 items-center gap-2 text-sm">
            <input
              type="checkbox"
              checked={permissions.includes(key)}
              onChange={(event) => {
                const checked = event.target.checked;
                setPermissions((previous) =>
                  checked ? [...previous, key] : previous.filter((item) => item !== key),
                );
              }}
            />
            {name}
          </label>
        ))}
      </fieldset>
      {notice && (
        <InlineNotice variant="error" role="alert">
          {notice}
        </InlineNotice>
      )}
      <div>
        <Button type="submit" loading={busy}>
          Salvar perfil
        </Button>
      </div>
    </form>
  );
}

function TeamMembers({ data, refresh }: { data: TeamData; refresh: () => void }) {
  const [busy, setBusy] = useState(false);
  const [notice, setNotice] = useState('');
  async function assign(email: string, profileId: number | null) {
    setNotice('');
    setBusy(true);
    try {
      await adminWrite('/api/admin/members', 'PUT', { email, profileId });
      refresh();
    } catch (error) {
      setNotice(error instanceof Error ? error.message : 'Não foi possível atualizar o acesso.');
    } finally {
      setBusy(false);
    }
  }
  return (
    <AdminPanel title="Atribuições a usuários">
      {data.profiles.length > 0 && (
        <form
          className="flex flex-wrap items-end gap-3 p-4"
          onSubmit={(event) => {
            event.preventDefault();
            const fields = new FormData(event.currentTarget);
            void assign(String(fields.get('email') ?? ''), Number(fields.get('role')));
          }}
        >
          <label className={labelClass}>
            E-mail de uma conta confirmada
            <input className={field} name="email" type="email" required />
          </label>
          <label className={labelClass}>
            Perfil
            <select className={field} name="role">
              {data.profiles.map((profile) => (
                <option key={profile.id} value={profile.id}>
                  {profile.name}
                </option>
              ))}
            </select>
          </label>
          <Button type="submit" loading={busy}>
            Atribuir
          </Button>
        </form>
      )}
      {notice && (
        <div className="p-4">
          <InlineNotice variant="error" role="alert">
            {notice}
          </InlineNotice>
        </div>
      )}
      {data.members.length > 0 ? (
        <AdminTable columns={['Conta', 'Perfil', 'Ação']}>
          {data.members.map((member) => (
            <tr key={member.email}>
              <td>
                <strong>{member.name}</strong>
                <small className="block">{member.email}</small>
              </td>
              <td>{data.profiles.find((profile) => profile.id === member.profile_id)?.name}</td>
              <td>
                <Button
                  size="small"
                  variant="secondary"
                  disabled={busy}
                  onClick={() => {
                    if (window.confirm('Revogar o perfil atribuído a ' + member.email + '?'))
                      void assign(member.email, null);
                  }}
                >
                  Revogar perfil
                </Button>
              </td>
            </tr>
          ))}
        </AdminTable>
      ) : (
        <AdminState empty="Nenhum perfil personalizado atribuído." />
      )}
    </AdminPanel>
  );
}

export function AdminTeam() {
  const [selected, setSelected] = useState<Profile | null>(null);
  const [revision, setRevision] = useState(0);
  const result = useAdminQuery<TeamData>('/api/admin/profiles', revision);
  const data = result?.data;
  const refresh = () => {
    setSelected(null);
    setRevision((value) => value + 1);
  };
  return (
    <>
      <AdminHeading
        title="Equipe e perfis"
        detail="Defina as permissões de cada função e atribua o perfil a contas verificadas."
      />
      {data ? (
        <>
          <AdminPanel
            title="Perfis personalizados"
            action={
              selected && (
                <Button size="small" variant="secondary" onClick={() => setSelected(null)}>
                  Novo perfil
                </Button>
              )
            }
          >
            {data.profiles.length > 0 && (
              <ul className="flex flex-wrap gap-2 p-4">
                {data.profiles.map((profile) => (
                  <li key={profile.id}>
                    <Button
                      size="small"
                      variant={selected?.id === profile.id ? 'primary' : 'secondary'}
                      onClick={() => setSelected(profile)}
                    >
                      {profile.name}
                    </Button>
                  </li>
                ))}
              </ul>
            )}
            <ProfileForm
              key={selected?.id ?? 'new'}
              data={data}
              profile={selected}
              refresh={refresh}
            />
          </AdminPanel>
          <TeamMembers data={data} refresh={refresh} />
        </>
      ) : (
        <AdminPanel>
          <AdminState error={result?.error} loading="Consultando equipe…" />
        </AdminPanel>
      )}
    </>
  );
}

export function AdminOwners() {
  const result = useAdminQuery<{
    requests: { userId: string; fullName: string; email: string; requestedAt: string }[];
  }>('/api/admin/owner-requests');
  return (
    <>
      <AdminHeading title="Proprietários" detail="Pedidos de acesso ao portal de proprietários." />
      <AdminPanel title="Solicitações pendentes">
        {result?.data?.requests.length ? (
          <AdminTable columns={['Solicitante', 'E-mail', 'Data']}>
            {result.data.requests.map((row) => (
              <tr key={row.userId}>
                <td>{row.fullName}</td>
                <td>{row.email}</td>
                <td>{localDate(row.requestedAt)}</td>
              </tr>
            ))}
          </AdminTable>
        ) : (
          <AdminState
            error={result?.error}
            loading={!result ? 'Consultando proprietários…' : undefined}
          />
        )}
      </AdminPanel>
    </>
  );
}

export function AdminAudit() {
  const [page, setPage] = useState(1);
  const result = useAdminQuery<
    AdminPage<{
      id: number;
      actor: string | null;
      action: string;
      target: string;
      created_at: string;
    }>
  >(queryPath('/api/admin/audit', { page }));
  return (
    <>
      <AdminHeading
        title="Auditoria"
        detail="Histórico de alterações no acesso da equipe, avaliações e conteúdo na Stays."
      />
      <AdminPanel title="Atividade do painel">
        {result?.data?.items.length ? (
          <AdminTable columns={['Horário', 'Responsável', 'Ação', 'Registro']}>
            {result.data.items.map((event) => (
              <tr key={event.id}>
                <td>{localDate(event.created_at)}</td>
                <td>{event.actor ?? 'Indisponível'}</td>
                <td>{event.action.replace(/_/g, ' ')}</td>
                <td className="break-all">{event.target}</td>
              </tr>
            ))}
          </AdminTable>
        ) : (
          <AdminState
            error={result?.error}
            loading={!result ? 'Consultando auditoria…' : undefined}
          />
        )}
        {result?.data && <AdminPager page={page} more={result.data.hasMore} setPage={setPage} />}
      </AdminPanel>
    </>
  );
}
