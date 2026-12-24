# Otimização Mobile 4G, Remoção de Popups e Quebra de Bundle

Data: 2026-12-24

## Objetivo
- Remover completamente o assistente `SofiaAssistantModal` e seus artefatos no frontend/backend.
- Reduzir o tempo de carregamento inicial e melhorar cache em redes móveis 4G.
- Eliminar o comportamento de popup no detalhe da acomodação mantendo o mesmo visual.

## Alterações realizadas

### 1. Remoção completa da Sofia
- Removidos `src/components/assistant/` (`SofiaAssistantModal.tsx`, `SofiaAssistantTrigger.tsx`), `src/utils/sofiaConcierge.ts`, `app/Http/Controllers/Api/SofiaController.php`, `resources/data/sofia-concierge.cjs` e testes dedicados.
- Removidas referências em `src/App.tsx`, `src/components/AppOverlayLayer.tsx`, `src/hooks/useAppOverlayActions.ts`, `src/components/search/StaysSearchWidget.tsx`, `src/services/crcnBackendApi.ts`, `routes/api.php`, `app/Providers/AppServiceProvider.php`, `server.ts`, `.env.example` e `package.json`.

### 2. Sprint 1 — Quebra de bundle e cache 4G
- **`vite.config.ts`**: configurado `build.rollupOptions.output.manualChunks` para separar `vendor-react` (`react`, `react-dom`) e `vendor-icons` (`lucide-react`), permitindo cache de longo prazo entre deploys.
- **`src/App.tsx`**: `LegalDocumentPage`, `NotFoundPage` e `CheckoutRecoveryPage` convertidos para `React.lazy` + `Suspense`.

#### Métricas de build (`vite build`)
| Artefato | Antes | Depois |
| --- | --- | --- |
| `index-*.js` | 544,19 kB (158,94 kB gzip) | **293,41 kB (83,00 kB gzip)** (-46%) |
| `vendor-react-*.js` | (no `index.js`) | 223,23 kB (69,18 kB gzip) — cacheável |
| `vendor-icons-*.js` | (no `index.js`) | 31,95 kB (6,96 kB gzip) — cacheável |
| Aviso de chunk > 500 kB | Sim | **Eliminado** |

### 3. Sprint 2 — Detalhe do imóvel como página cheia (sem popup)
- **`src/components/AppOverlayLayer.tsx`**: `<PropertyDetailModal>` agora renderiza com `presentation="page"` (sem backdrop/modal `fixed inset-0`).
- **`src/App.tsx`**: quando `selectedProperty` está ativo, `<MainContentRouter>` é desmontado para liberar memória no mobile e `<AppFooter>` fica posicionado abaixo do conteúdo da página. A restauração de URL e scroll continua gerenciada por `useAccommodationRouting.ts`.

### 4. Sprint 3 — Verificação de mídia 4G
- Confirmado que `src/components/property/PropertyCard.tsx` já utiliza `IntersectionObserver` (`rootMargin: '200px'`) combinado com fila sequencial em `src/services/imobSysCardMedia.ts`.

## Validação
- `npx tsc --noEmit -p tsconfig.frontend.json`: passou sem erros.
- `npx vite build`: passou sem erros nem avisos de chunk > 500 kB.
- `npx tsx --test tests/appOverlayLayer.test.ts tests/accommodationRouting.test.ts tests/propertyDetailBookingAccessibility.test.ts tests/mainContentRouter.test.ts`: **75/75 passaram**.
- `php artisan test --compact tests/Feature/BookingApiTest.php`: **26/26 passaram**.
