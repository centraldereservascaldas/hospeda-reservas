import { useEffect, useRef, useState } from 'react';
import { Button } from '../Button';
import { InlineNotice } from '../InlineNotice';
import { StatusBadge } from '../StatusBadge';
import {
  AdminPager,
  AdminPanel,
  AdminState,
  AdminTable,
  DetailFields,
  field,
  labelClass,
} from './AdminUi';
import { adminWrite, localDate, queryPath, useAdminQuery } from './adminData';

interface AffiliateRequest {
  user_id: string;
  full_name: string;
  created_at: string;
  documentsRequired: boolean;
  application: {
    version: string;
    profileType: 'individual' | 'company';
    companyName: string | null;
    promotionChannel: string | null;
    documentsCurrent: boolean;
  } | null;
}

export function AffiliateRequests() {
  const [page, setPage] = useState(1);
  const [revision, setRevision] = useState(0);
  const [selected, setSelected] = useState<AffiliateRequest | null>(null);
  const [rate, setRate] = useState('3.5');
  const [reviewed, setReviewed] = useState(false);
  const [decision, setDecision] = useState<'approve' | 'reject' | null>(null);
  const [busy, setBusy] = useState(false);
  const [notice, setNotice] = useState<{ text: string; error: boolean } | null>(null);
  const heading = useRef<HTMLHeadingElement>(null);
  const returnTarget = useRef<string | null>(null);
  const result = useAdminQuery<{ accounts: AffiliateRequest[]; hasMore: boolean }>(
    selected ? null : queryPath('/api/owner/admin/affiliates', { page }),
    revision,
  );

  useEffect(() => {
    if (selected) {
      heading.current?.focus();
    } else if (returnTarget.current && result?.data) {
      document.getElementById('affiliate-review-' + returnTarget.current)?.focus();
      returnTarget.current = null;
    }
  }, [selected, result]);

  function open(request: AffiliateRequest) {
    returnTarget.current = request.user_id;
    setSelected(request);
    setRate('3.5');
    setReviewed(false);
    setDecision(null);
    setNotice(null);
  }

  function back() {
    setSelected(null);
    setDecision(null);
    setNotice(null);
  }

  const percentage = Number(rate);
  const validRate =
    rate.trim() !== '' && Number.isFinite(percentage) && percentage >= 0 && percentage <= 100;
  const documentsReady =
    !selected?.documentsRequired || !!(selected.application?.documentsCurrent && reviewed);

  async function confirmDecision() {
    if (
      !selected ||
      !decision ||
      busy ||
      (decision === 'approve' && (!validRate || !documentsReady))
    )
      return;
    setBusy(true);
    setNotice(null);
    const base = '/api/owner/admin/affiliates/' + encodeURIComponent(selected.user_id);
    try {
      if (decision === 'approve') {
        await adminWrite(base + '/approve', 'POST', {
          commissionBasisPoints: Math.round(percentage * 100),
          ...(selected.documentsRequired &&
            selected.application && {
              applicationVersion: selected.application.version,
              documentsReviewed: reviewed,
            }),
        });
      } else {
        await adminWrite(base + '/status', 'POST', { action: 'reject' });
      }
      setNotice({
        text: decision === 'approve' ? 'Afiliado aprovado.' : 'Solicitação recusada.',
        error: false,
      });
      returnTarget.current = null;
      setSelected(null);
      setDecision(null);
      setRevision((value) => value + 1);
    } catch (error) {
      setNotice({
        text: error instanceof Error ? error.message : 'Não foi possível registrar a decisão.',
        error: true,
      });
      setDecision(null);
    } finally {
      setBusy(false);
    }
  }

  return (
    <AdminPanel title={selected ? 'Análise da solicitação' : 'Solicitações aguardando análise'}>
      {notice && (
        <div className="p-4">
          <InlineNotice variant={notice.error ? 'error' : 'success'}>{notice.text}</InlineNotice>
        </div>
      )}
      {selected ? (
        <div className="space-y-5 p-4 sm:p-5">
          <Button variant="secondary" size="small" onClick={back} disabled={busy}>
            Voltar às solicitações
          </Button>
          <h3 ref={heading} tabIndex={-1} className="text-xl font-extrabold text-neutral-950">
            {selected.full_name}
          </h3>
          <DetailFields
            fields={[
              ['Situação', 'Em análise'],
              ['Solicitado em', localDate(selected.created_at)],
              [
                'Tipo de cadastro',
                selected.application
                  ? selected.application.profileType === 'company'
                    ? 'Pessoa jurídica'
                    : 'Pessoa física'
                  : null,
              ],
              ['Razão social', selected.application?.companyName],
              ['Canal de divulgação', selected.application?.promotionChannel],
            ]}
          />
          <section className="space-y-3 rounded-xl border border-neutral-200 p-4">
            <h4 className="font-bold">Documentos do cadastro</h4>
            {selected.documentsRequired ? (
              selected.application?.documentsCurrent ? (
                <>
                  {[
                    'identity',
                    ...(selected.application.profileType === 'company' ? ['company'] : []),
                  ].map((document) => (
                    <a
                      key={document}
                      className="block font-semibold text-orange-800 underline focus-visible:outline-2"
                      href={
                        '/api/owner/admin/affiliates/' +
                        encodeURIComponent(selected.user_id) +
                        '/documents/' +
                        document +
                        '?version=' +
                        encodeURIComponent(selected.application!.version)
                      }
                      download
                    >
                      {document === 'identity'
                        ? 'Baixar documento de identificação'
                        : 'Baixar comprovante do CNPJ'}
                    </a>
                  ))}
                  <label className="flex items-start gap-3 text-sm">
                    <input
                      type="checkbox"
                      className="mt-1"
                      checked={reviewed}
                      onChange={(event) => setReviewed(event.target.checked)}
                      disabled={busy}
                    />
                    Conferi os documentos deste cadastro
                  </label>
                </>
              ) : (
                <InlineNotice variant="warning">
                  O cadastro precisa de documentos atualizados para ser aprovado.
                </InlineNotice>
              )
            ) : (
              <p className="text-sm text-neutral-600">
                Este cadastro não exige documentos para aprovação.
              </p>
            )}
          </section>
          <label className={labelClass + ' max-w-xs'}>
            Percentual de comissão (%)
            <input
              className={field}
              type="number"
              min="0"
              max="100"
              step="0.01"
              value={rate}
              onChange={(event) => setRate(event.target.value)}
              disabled={busy}
            />
          </label>
          {!validRate && (
            <p role="alert" className="text-sm text-red-700">
              Informe um percentual entre 0 e 100.
            </p>
          )}
          {!documentsReady && (
            <p className="text-sm text-neutral-600">
              Confira os documentos atuais para liberar a aprovação.
            </p>
          )}
          {decision ? (
            <div className="space-y-3 rounded-xl border border-neutral-300 p-4">
              <p className="font-semibold">
                {decision === 'approve'
                  ? 'Confirmar aprovação com comissão de ' + rate + '%?'
                  : 'Confirmar recusa desta solicitação?'}
              </p>
              <div className="flex flex-wrap gap-2">
                <Button
                  variant={decision === 'reject' ? 'danger' : 'primary'}
                  loading={busy}
                  onClick={() => void confirmDecision()}
                >
                  Confirmar decisão
                </Button>
                <Button variant="secondary" disabled={busy} onClick={() => setDecision(null)}>
                  Cancelar
                </Button>
              </div>
            </div>
          ) : (
            <div className="flex flex-wrap gap-2">
              <Button
                disabled={!validRate || !documentsReady}
                onClick={() => setDecision('approve')}
              >
                Aprovar afiliado
              </Button>
              <Button variant="secondary" onClick={() => setDecision('reject')}>
                Recusar solicitação
              </Button>
            </div>
          )}
        </div>
      ) : result?.data?.accounts.length ? (
        <>
          <AdminTable columns={['Perfil', 'Situação', 'Solicitado em', 'Ação']}>
            {result.data.accounts.map((request) => (
              <tr key={request.user_id}>
                <td className="font-bold">{request.full_name}</td>
                <td>
                  <StatusBadge>Em análise</StatusBadge>
                </td>
                <td>{localDate(request.created_at)}</td>
                <td>
                  <Button
                    id={'affiliate-review-' + request.user_id}
                    variant="secondary"
                    size="small"
                    aria-label={'Analisar solicitação de ' + request.full_name}
                    onClick={() => open(request)}
                  >
                    Analisar
                  </Button>
                </td>
              </tr>
            ))}
          </AdminTable>
          <AdminPager page={page} more={result.data.hasMore} setPage={setPage} />
        </>
      ) : (
        <>
          <AdminState
            error={result?.error}
            loading={!result ? 'Consultando solicitações…' : undefined}
            empty="Nenhuma solicitação pendente."
          />
          {result?.data && <AdminPager page={page} more={result.data.hasMore} setPage={setPage} />}
          {result?.error && (
            <div className="p-4">
              <Button variant="secondary" onClick={() => setRevision((value) => value + 1)}>
                Tentar novamente
              </Button>
            </div>
          )}
        </>
      )}
    </AdminPanel>
  );
}
