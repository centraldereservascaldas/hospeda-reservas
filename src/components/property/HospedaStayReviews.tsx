import { useEffect, useState, type FormEvent } from 'react';
import { apiFetch, ensureCsrfCookie } from '../../services/apiFetch';
import { Button } from '../Button';
import { InlineNotice } from '../InlineNotice';

interface PublishedReview {
  id: number;
  rating: number;
  body: string;
  published_at: string;
}
interface PublicReviews {
  items: PublishedReview[];
  count: number;
  average: number | null;
}

export function HospedaStayReviews({ listingId }: { listingId: string }) {
  const [data, setData] = useState<PublicReviews | null>(null);
  useEffect(() => {
    const controller = new AbortController();
    void apiFetch('/api/public/accommodations/' + encodeURIComponent(listingId) + '/reviews', {
      signal: controller.signal,
      headers: { Accept: 'application/json' },
    })
      .then(async (response) => {
        if (!response.ok || controller.signal.aborted) return;
        const payload = (await response.json()) as PublicReviews;
        if (!controller.signal.aborted && Array.isArray(payload.items)) setData(payload);
      })
      .catch(() => {});
    return () => controller.abort();
  }, [listingId]);
  if (!data?.items.length) return null;

  return (
    <section aria-label="Avaliações verificadas do Hospeda" className="grid gap-4 py-5">
      <div>
        <h2 className="text-lg font-extrabold text-neutral-950">
          Avaliações de estadias no Hospeda
        </h2>
        <p className="text-sm text-neutral-600">
          {data.average?.toLocaleString('pt-BR')} / 5 · {data.count}{' '}
          {data.count === 1 ? 'avaliação' : 'avaliações'}
        </p>
      </div>
      <ul className="grid gap-3 sm:grid-cols-2">
        {data.items.map((review) => (
          <li key={review.id} className="rounded-2xl border border-neutral-200 bg-white p-4">
            <div className="flex flex-wrap justify-between gap-2">
              <strong className="text-sm">Hóspede verificado</strong>
              <span aria-label={'Nota ' + review.rating + ' de 5'}>{review.rating} / 5</span>
            </div>
            <p className="mt-2 whitespace-pre-wrap break-words text-sm text-neutral-700">
              {review.body}
            </p>
          </li>
        ))}
      </ul>
    </section>
  );
}

export function SubmitHospedaReview({ reference }: { reference: string }) {
  const [opened, setOpened] = useState(false);
  const [busy, setBusy] = useState(false);
  const [sent, setSent] = useState(false);
  const [error, setError] = useState('');

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const values = new FormData(event.currentTarget);
    setBusy(true);
    setError('');
    try {
      await ensureCsrfCookie();
      const response = await apiFetch(
        '/api/my-direct-booking-orders/' + encodeURIComponent(reference) + '/review',
        {
          method: 'POST',
          headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
          body: JSON.stringify({
            rating: Number(values.get('rating')),
            body: String(values.get('body') ?? ''),
          }),
        },
      );
      if (!response.ok) {
        const payload: unknown = await response.json().catch(() => null);
        const message =
          payload && typeof payload === 'object' && 'message' in payload ? payload.message : null;
        throw new Error(
          typeof message === 'string' ? message : 'Não foi possível enviar a avaliação.',
        );
      }
      setSent(true);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : 'Não foi possível enviar a avaliação.');
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="mt-4 border-t border-neutral-100 pt-3">
      {sent ? (
        <InlineNotice variant="success" role="status">
          Avaliação recebida para moderação.
        </InlineNotice>
      ) : opened ? (
        <form className="grid gap-3" onSubmit={(event) => void submit(event)}>
          <label className="grid gap-1 text-sm font-semibold">
            Nota da estadia
            <select
              className="min-h-11 rounded-xl border border-neutral-300 px-3"
              name="rating"
              required
            >
              <option value="">Selecione</option>
              {[5, 4, 3, 2, 1].map((value) => (
                <option key={value} value={value}>
                  {value} de 5
                </option>
              ))}
            </select>
          </label>
          <label className="grid gap-1 text-sm font-semibold">
            Como foi sua estadia?
            <textarea
              name="body"
              rows={3}
              maxLength={2000}
              required
              className="rounded-xl border border-neutral-300 p-3"
            />
          </label>
          {error && (
            <InlineNotice variant="error" role="alert">
              {error}
            </InlineNotice>
          )}
          <div className="flex flex-wrap gap-2">
            <Button type="submit" size="small" loading={busy}>
              Enviar avaliação
            </Button>
            <Button size="small" variant="quiet" disabled={busy} onClick={() => setOpened(false)}>
              Cancelar
            </Button>
          </div>
        </form>
      ) : (
        <Button size="small" variant="secondary" onClick={() => setOpened(true)}>
          Avaliar estadia
        </Button>
      )}
    </div>
  );
}
