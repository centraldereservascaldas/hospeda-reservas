import { useEffect, useState } from 'react';
import { apiFetch, ensureCsrfCookie } from '../../services/apiFetch';

export class AdminRequestError extends Error {
  constructor(
    public readonly status: number,
    message: string,
  ) {
    super(message);
  }
}

export async function adminRequest<T>(
  path: string,
  init: NonNullable<Parameters<typeof apiFetch>[1]> = {},
): Promise<T> {
  const headers = new Headers(init.headers);
  headers.set('Accept', 'application/json');
  if (init.body && typeof init.body === 'string') headers.set('Content-Type', 'application/json');
  const response = await apiFetch(path, { ...init, headers, cache: 'no-store' });
  const payload: unknown = await response.json().catch(() => null);
  if (!response.ok) {
    const details =
      payload && typeof payload === 'object' && 'message' in payload ? payload.message : null;
    throw new AdminRequestError(
      response.status,
      typeof details === 'string' ? details : 'Não foi possível concluir a consulta.',
    );
  }
  return payload as T;
}

export async function adminWrite<T>(
  path: string,
  method: 'POST' | 'PUT' | 'PATCH',
  body: object,
): Promise<T> {
  await ensureCsrfCookie();
  return adminRequest<T>(path, {
    method,
    body: body instanceof FormData ? body : JSON.stringify(body),
  });
}

type QueryResult<T> = { data: T; error?: undefined } | { data?: undefined; error: Error };
export interface AdminPage<T> {
  items: T[];
  hasMore: boolean;
}

export function useAdminQuery<T>(url: string | null, revision = 0) {
  const key = url === null ? null : revision + ':' + url;
  const [state, setState] = useState<{ key: string; result: QueryResult<T> } | null>(null);
  useEffect(() => {
    if (url === null || key === null) return;
    const controller = new AbortController();
    void adminRequest<T>(url, { signal: controller.signal })
      .then((data) => {
        if (!controller.signal.aborted) setState({ key, result: { data } });
      })
      .catch((error: unknown) => {
        if (!controller.signal.aborted)
          setState({
            key,
            result: { error: error instanceof Error ? error : new Error('Consulta indisponível.') },
          });
      });
    return () => controller.abort();
  }, [key, url]);
  return state?.key === key ? state?.result : undefined;
}

export function queryPath(path: string, filters: Record<string, string | number | undefined>) {
  const params = new URLSearchParams();
  Object.entries(filters).forEach(([key, value]) => {
    if (value !== '' && value !== undefined) params.set(key, String(value));
  });
  return params.size ? path + '?' + params.toString() : path;
}

export const brNumber = new Intl.NumberFormat('pt-BR');
export function currency(value: number | string | null | undefined, code = 'BRL') {
  if (
    value === null ||
    value === undefined ||
    value === '' ||
    !Number.isFinite(Number(value)) ||
    !/^[A-Z]{3}$/.test(code)
  )
    return 'Indisponível';
  return new Intl.NumberFormat('pt-BR', { style: 'currency', currency: code }).format(
    Number(value),
  );
}

export function localDate(value?: string | null) {
  if (!value) return 'Indisponível';
  const asIso = value.replace(' ', 'T');
  const dateOnly = /^\d{4}-\d{2}-\d{2}$/.test(value);
  const withoutZone = !/(?:Z|[+-]\d{2}:?\d{2})$/i.test(asIso);
  const date = new Date(dateOnly ? value + 'T12:00:00-03:00' : asIso + (withoutZone ? 'Z' : ''));
  if (!Number.isFinite(date.valueOf())) return 'Indisponível';
  return new Intl.DateTimeFormat('pt-BR', {
    timeZone: 'America/Sao_Paulo',
    dateStyle: 'short',
    ...(dateOnly ? {} : { timeStyle: 'short' }),
  }).format(date);
}
