import type { Property } from '../types';
import { isFiniteNumber, isIsoDate, isProperty, isRecord } from '../utils/apiValidation';
import { apiFetch } from './apiFetch';

export interface SofiaChatResponse {
  success: boolean;
  reply: string;
  matchedProperties: Property[];
  suggestedFilters?: { destination?: string; guests?: number; from?: string; to?: string };
  totalFound?: number;
  assistant?: 'openai' | 'catalog';
}

const isSuggestedFilters = (
  value: unknown,
): value is NonNullable<SofiaChatResponse['suggestedFilters']> =>
  isRecord(value) &&
  (value.destination === undefined || typeof value.destination === 'string') &&
  (value.guests === undefined ||
    (isFiniteNumber(value.guests) && Number.isInteger(value.guests) && value.guests >= 1)) &&
  (value.from === undefined || isIsoDate(value.from)) &&
  (value.to === undefined || isIsoDate(value.to)) &&
  (value.from === undefined || value.to === undefined || value.to > value.from);

export const sofiaApi = {
  async chatWithSofia(
    message: string,
    history: Array<{ role: 'user' | 'assistant'; content: string }> = [],
  ): Promise<SofiaChatResponse> {
    try {
      const res = await apiFetch('/api/sofia/chat', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ message, history }),
      });
      const result: unknown = await res.json();
      if (!res.ok || !isRecord(result) || result.success !== true) {
        return {
          success: false,
          reply:
            isRecord(result) && typeof result.message === 'string'
              ? result.message
              : 'A Sofia está temporariamente indisponível. Tente novamente em instantes.',
          matchedProperties: [],
        };
      }
      if (
        typeof result.reply !== 'string' ||
        !Array.isArray(result.matchedProperties) ||
        !result.matchedProperties.every(isProperty) ||
        (result.suggestedFilters !== undefined && !isSuggestedFilters(result.suggestedFilters)) ||
        (result.totalFound !== undefined &&
          (!isFiniteNumber(result.totalFound) ||
            !Number.isInteger(result.totalFound) ||
            result.totalFound < 0)) ||
        (result.assistant !== undefined &&
          result.assistant !== 'openai' &&
          result.assistant !== 'catalog')
      ) {
        return {
          success: false,
          reply: 'A Sofia retornou uma resposta inválida. Tente novamente em instantes.',
          matchedProperties: [],
        };
      }
      return {
        success: true,
        reply: result.reply,
        matchedProperties: result.matchedProperties,
        ...(isSuggestedFilters(result.suggestedFilters)
          ? { suggestedFilters: result.suggestedFilters }
          : {}),
        ...(typeof result.totalFound === 'number' ? { totalFound: result.totalFound } : {}),
        ...(result.assistant === 'openai' || result.assistant === 'catalog'
          ? { assistant: result.assistant }
          : {}),
      };
    } catch (err) {
      console.warn('Fallback local Sofia processing:', err);
      return {
        success: true,
        reply:
          'Não consegui consultar a Sofia agora. Tente novamente em instantes ou pesquise as acomodações diretamente no site.',
        matchedProperties: [],
      };
    }
  },
};
