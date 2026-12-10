import { useCallback, useEffect, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import {
  ArrowUpRight,
  BadgeDollarSign,
  BookOpen,
  ChartNoAxesCombined,
  ChevronDown,
  CircleHelp,
  ClipboardList,
  Copy,
  GraduationCap,
  House,
  KeyRound,
  LogOut,
  Link2,
  MousePointer2,
  Search,
  Settings,
  UserRound,
  Wallet,
} from 'lucide-react';
import { LogoCRCN } from '../LogoCRCN';
import { apiFetch, ensureCsrfCookie } from '../../services/apiFetch';
import type { AccountSession } from '../../hooks/useAccountSession';
import { AffiliateApplicationForm, type AffiliateApplication } from './AffiliateApplicationForm';
import { AffiliateAdminPanel } from './AffiliateAdminPanel';
import { AffiliatePagination } from './AffiliatePagination';
import './affiliate-portal.css';

type Property = {
  id: string;
  staysListingId?: string;
  title?: string;
  name?: string;
  images?: string[];
  dataSource?: string;
};
type PropertySourceFilter = 'all' | 'stays' | 'imobsys';
type Conversion = {
  listing_id: string;
  supplier?: 'stays' | 'imobsys';
  supplier_property_id?: string | null;
  partner_payment_status?: string | null;
  partner_payment_verified?: boolean | null;
  check_in: string;
  check_out: string;
  booking_status: string;
  stays_status?: string | null;
  stays_sync_state?: 'disabled' | 'current' | 'review';
  commission_status: string;
  approved_amount_cents: number | null;
  base_amount_cents?: number | null;
  charged_amount_cents?: number | null;
  estimated_commission_cents?: number | null;
  previewLabel?: string;
};
type ConversionFilters = {
  listingId: string;
  commissionStatus: string;
  from: string;
  to: string;
};
type ClickRange = 'today' | 'yesterday' | '7d' | '14d' | '30d' | '60d' | '90d' | '180d' | 'all' | 'custom';
type ClickDay = { date: string; clicks: number };
type PortalTab = 'overview' | 'links' | 'commissions' | 'finance' | 'school' | 'admin' | 'profile';
type LinkFeedback = { text: string; error?: boolean };

const affiliateTabPaths: Record<PortalTab, string> = {
  overview: '/afiliados',
  links: '/afiliados/links',
  commissions: '/afiliados/reservas',
  finance: '/afiliados/comissoes',
  school: '/afiliados/escola',
  profile: '/afiliados/perfil',
  admin: '/afiliados/administracao',
};

function affiliateTabFromPath(): PortalTab {
  const path = window.location.pathname.replace(/\/+$/, '') || '/';
  return (Object.entries(affiliateTabPaths).find(([, value]) => value === path)?.[0] as PortalTab | undefined) ?? 'overview';
}

function affiliateAuthMode(): 'login' | 'signup' | 'recovery' {
  const path = window.location.pathname.replace(/\/+$/, '');
  if (path === '/afiliados/cadastro' || new URLSearchParams(window.location.search).get('cadastro') === '1') return 'signup';
  return path === '/afiliados/recuperar-senha' ? 'recovery' : 'login';
}


const portalNavigation = [
  ['overview', 'Início', House],
  ['links', 'Links', Link2],
  ['commissions', 'Reservas', ClipboardList],
  ['finance', 'Comissões', Wallet],
] as const;
type SchoolLesson = { title: string; body: string };
type SchoolTrack = {
  id: string;
  category: string;
  title: string;
  description: string;
  lessons: SchoolLesson[];
  format?: 'templates';
};
const schoolTracks: SchoolTrack[] = [
  {
    id: 'primeiro-link',
    category: 'Comece aqui',
    title: 'Seu primeiro link de afiliado',
    description: 'Aprenda a escolher um imóvel e compartilhar um link rastreável.',
    lessons: [
      { title: 'Escolha um imóvel para recomendar', body: 'Na área Divulgar imóveis, busque uma acomodação que combine com o destino, o perfil e o orçamento do seu público. Consulte a página pública para conhecer os detalhes antes de recomendar.' },
      { title: 'Gere e confira seu link', body: 'Use a ação de criar link e abra o endereço gerado para confirmar que ele leva à página desejada. O link registra os acessos atribuídos ao seu perfil.' },
      { title: 'Compartilhe com contexto', body: 'Apresente por que aquela hospedagem pode ser interessante. Preço, disponibilidade e condições são confirmados no site no momento da consulta.' },
    ],
  },
  {
    id: 'divulgacao',
    category: 'Divulgação',
    title: 'Divulgue com confiança',
    description: 'Boas práticas para recomendar hospedagens de forma clara e útil.',
    lessons: [
      { title: 'Fale com o seu público', body: 'Explique para quem a hospedagem pode fazer sentido e quais detalhes você verificou. Uma recomendação específica ajuda mais do que apenas publicar um endereço.' },
      { title: 'Seja transparente', body: 'Informe quando o conteúdo contém um link de afiliado. Não prometa preço, disponibilidade, benefício ou resultado que não esteja confirmado na página oficial.' },
      { title: 'Mantenha a informação atual', body: 'Condições de hospedagem podem mudar. Direcione as pessoas para conferir preço, disponibilidade, regras e detalhes atualizados diretamente no site.' },
    ],
  },
  {
    id: 'modelos-divulgacao',
    format: 'templates',
    category: 'Material de divulgação',
    title: 'Mensagens prontas para compartilhar',
    description: 'Copie um modelo, adapte ao seu público e troque [seu link] pelo seu link de afiliado.',
    lessons: [
      {
        title: 'WhatsApp',
        body: 'Oi! Se você está planejando ir a Caldas Novas, aqui vai uma sugestão de hospedagem. Dá pra conferir as fotos, as datas e os preços por aqui: [seu link]. Esse é meu link de afiliado e eu posso ganhar comissão se você reservar por ele.',
      },
      {
        title: 'Status do WhatsApp',
        body: 'Vai para Caldas Novas? Dá uma olhada nesta hospedagem e confira as datas disponíveis: [seu link]. Link de afiliado. Posso ganhar comissão pela reserva.',
      },
      {
        title: 'Legenda para as redes sociais',
        body: 'Procurando onde ficar em Caldas Novas? Veja esta opção, confira a localização e consulte o preço para as datas da sua viagem: [seu link]. Este é um link de afiliado e eu posso receber comissão por reservas feitas por ele.',
      },
    ],
  },
  {
    id: 'resultados',
    category: 'Resultados',
    title: 'Entenda seus resultados',
    description: 'Saiba diferenciar cliques, reservas atribuídas e comissões.',
    lessons: [
      { title: 'Cliques mostram interesse', body: 'O painel conta acessos aos seus links no período selecionado. Um clique não significa necessariamente que uma reserva foi concluída.' },
      { title: 'Acompanhe indicações', body: 'A área Indicações mostra reservas atribuídas e os estados disponíveis no programa. As informações pessoais dos hóspedes continuam privadas.' },
      { title: 'Comissão depende da validação', body: 'Valores podem aparecer como indisponíveis enquanto a reserva não atende aos critérios de validação. O financeiro do portal informa quando os dados reais de saldo e repasse estiverem disponíveis.' },
    ],
  },
];
const clickRangeOptions: Array<{ value: ClickRange; label: string }> = [
  { value: 'today', label: 'Hoje' },
  { value: 'yesterday', label: 'Ontem' },
  { value: '7d', label: '7 dias' },
  { value: '14d', label: '14 dias' },
  { value: '30d', label: '30 dias' },
  { value: '60d', label: '60 dias' },
  { value: '90d', label: '90 dias' },
  { value: '180d', label: '180 dias' },
  { value: 'all', label: 'Todo o período' },
  { value: 'custom', label: 'Personalizado' },
];

function dateInputValue(date: Date): string {
  const year = date.getFullYear();
  const month = String(date.getMonth() + 1).padStart(2, '0');
  const day = String(date.getDate()).padStart(2, '0');
  return `${year}-${month}-${day}`;
}

function dateFromInput(value: string): Date {
  const [year, month, day] = value.split('-').map(Number);
  return new Date(year, month - 1, day, 12);
}

function clickDateBounds(
  range: ClickRange,
  customFrom: string,
  customTo: string,
  today = new Date(),
): { from: string | null; to: string } {
  const end = new Date(today.getFullYear(), today.getMonth(), today.getDate(), 12);
  if (range === 'all') return { from: null, to: dateInputValue(end) };
  if (range === 'custom') return { from: customFrom || null, to: customTo };
  if (range === 'yesterday') end.setDate(end.getDate() - 1);
  const from = new Date(end);
  const dayCount = range === 'today' || range === 'yesterday' ? 1 : Number.parseInt(range, 10);
  from.setDate(from.getDate() - dayCount + 1);
  return { from: dateInputValue(from), to: dateInputValue(end) };
}

function fillClickDays(days: ClickDay[], from: string, to: string): ClickDay[] {
  if (!from || !to || from > to) return [];
  const counts = new Map(days.map((day) => [day.date, day.clicks]));
  const result: ClickDay[] = [];
  const date = dateFromInput(from);
  const end = dateFromInput(to);
  while (date <= end && result.length < 4000) {
    const key = dateInputValue(date);
    result.push({ date: key, clicks: counts.get(key) ?? 0 });
    date.setDate(date.getDate() + 1);
  }
  return result;
}

function isClickDay(value: unknown): value is ClickDay {
  return (
    typeof value === 'object' &&
    value !== null &&
    'date' in value &&
    typeof value.date === 'string' &&
    /^\d{4}-\d{2}-\d{2}$/.test(value.date) &&
    'clicks' in value &&
    typeof value.clicks === 'number' &&
    Number.isSafeInteger(value.clicks) &&
    value.clicks >= 0
  );
}

function previewClickDays(range: ClickRange, customFrom: string, customTo: string): ClickDay[] {
  const bounds = clickDateBounds(range, customFrom, customTo);
  const today = new Date();
  const from = range === 'all' ? dateInputValue(new Date(today.getFullYear(), today.getMonth(), today.getDate() - 89, 12)) : bounds.from;
  if (!from || !bounds.to) return [];
  const days = fillClickDays([], from, bounds.to);
  return days.map((day, index) => ({ ...day, clicks: ((index * 7 + 3) % 11) + (index % 6 === 0 ? 4 : 0) }));
}

function ClickTrendChart({ days }: { days: ClickDay[] }) {
  const width = 760;
  const height = 230;
  const left = 18;
  const right = width - 18;
  const top = 14;
  const bottom = height - 32;
  const maximum = Math.max(1, ...days.map((day) => day.clicks));
  const points = days.map((day, index) => ({
    x: days.length < 2 ? width / 2 : left + (index / (days.length - 1)) * (right - left),
    y: bottom - (day.clicks / maximum) * (bottom - top),
  }));
  const linePath = points.map((point, index) => `${index === 0 ? 'M' : 'L'} ${point.x} ${point.y}`).join(' ');
  const areaPath = points.length > 0
    ? `${linePath} L ${points[points.length - 1].x} ${bottom} L ${points[0].x} ${bottom} Z`
    : '';
  const labelIndexes = [...new Set([0, Math.floor((days.length - 1) / 3), Math.floor(((days.length - 1) * 2) / 3), days.length - 1])];
  const totalClicks = days.reduce((total, day) => total + day.clicks, 0);
  const peakClicks = Math.max(0, ...days.map((day) => day.clicks));
  const dateFormatter = new Intl.DateTimeFormat('pt-BR', { day: '2-digit', month: 'short' });

  return (
    <div className="affiliate-chart-wrap">
      <svg
        className="affiliate-click-chart"
        viewBox={`0 0 ${width} ${height}`}
        role="img"
        aria-label={`Cliques por dia em ${days.length} dias. ${totalClicks} cliques no período. Maior valor diário: ${peakClicks}.`}
      >
        <defs>
          <linearGradient id="affiliate-click-area" x1="0" x2="0" y1="0" y2="1">
            <stop offset="0%" stopColor="#f97316" stopOpacity=".24" />
            <stop offset="100%" stopColor="#f97316" stopOpacity=".015" />
          </linearGradient>
        </defs>
        {[0, 1, 2, 3].map((line) => {
          const y = top + (line / 3) * (bottom - top);
          return <line key={line} x1={left} x2={right} y1={y} y2={y} className="affiliate-chart-gridline" />;
        })}
        {areaPath && <path d={areaPath} fill="url(#affiliate-click-area)" />}
        {linePath && <path d={linePath} className="affiliate-chart-line" />}
        {points.length > 0 && <circle cx={points[points.length - 1].x} cy={points[points.length - 1].y} r="4" className="affiliate-chart-point" />}
      </svg>
      <div className="affiliate-chart-labels" aria-hidden="true">
        {labelIndexes.map((index) => (
          <span key={`${days[index]?.date}-${index}`}>
            {days[index] ? dateFormatter.format(dateFromInput(days[index].date)) : ''}
          </span>
        ))}
      </div>
      {totalClicks === 0 && <p className="affiliate-chart-empty">Nenhum clique registrado nesse período.</p>}
    </div>
  );
}
const localPreviewProperties: Property[] = [
  {
    id: 'PREVIEW-AF-101',
    title: 'Flat moderno no Centro',
    images: [
      'https://images.unsplash.com/photo-1600210492486-724fe5c67fb0?auto=format&fit=crop&w=800&q=80',
    ],
  },
  {
    id: 'PREVIEW-AF-202',
    dataSource: 'imobsys-live',
    title: 'Apartamento com parque aquático',
    images: [
      'https://images.unsplash.com/photo-1571896349842-33c89424de2d?auto=format&fit=crop&w=800&q=80',
    ],
  },
  {
    id: 'PREVIEW-AF-303',
    title: 'Suíte para curtir em família',
    images: [
      'https://images.unsplash.com/photo-1611892440504-42a792e24d32?auto=format&fit=crop&w=800&q=80',
    ],
  },
];
const localPreviewConversions: Conversion[] = [
  {
    listing_id: 'PREVIEW-AF-101',
    previewLabel: 'Flat moderno no Centro',
    check_in: '2026-11-18',
    check_out: '2026-11-21',
    booking_status: 'concluido',
    commission_status: 'approved',
    approved_amount_cents: 12600,
  },
  {
    listing_id: 'PREVIEW-AF-202',
    previewLabel: 'Apartamento com parque aquático',
    check_in: '2026-12-05',
    check_out: '2026-12-08',
    booking_status: 'confirmado',
    commission_status: 'pending',
    approved_amount_cents: null,
  },
  {
    listing_id: 'PREVIEW-AF-303',
    previewLabel: 'Suíte para curtir em família',
    check_in: '2027-01-12',
    check_out: '2027-01-15',
    booking_status: 'cancelamento_solicitado',
    commission_status: 'rejected',
    approved_amount_cents: null,
  },
];
const commissionLabels: Record<string, string> = {
  pending: 'Pendente de aprovação',
  review: 'Em análise',
  approved: 'Aprovada',
  paid: 'Paga',
  rejected: 'Não aprovada',
  cancelled: 'Cancelada',
};
const bookingLabels: Record<string, string> = {
  cotado: 'Em andamento',
  pre_reservado: 'Pré-reserva',
  pagamento_pendente: 'Pagamento pendente',
  pago_em_confirmacao: 'Em confirmação',
  confirmado: 'Confirmada',
  concluido: 'Concluída',
  expirado: 'Expirada',
  cancelamento_solicitado: 'Cancelamento solicitado',
  reembolsado: 'Reembolsada',
  atencao_operacional: 'Em análise',
};
const staysReservationLabels: Record<string, string> = {
  reserved: 'Pré-reserva',
  booked: 'Reservada',
  canceled: 'Cancelada',
  blocked: 'Bloqueada',
};
const commissionExplanations: Record<string, string> = {
  pending: 'A indicação foi registrada. A comissão aguarda a confirmação da estadia e do pagamento.',
  review: 'A comissão está em revisão pela equipe. O valor fica oculto enquanto os dados são conferidos.',
  approved: 'A estadia foi concluída e a comissão aprovada. O repasse ainda não foi marcado como pago.',
  paid: 'O pagamento desta comissão foi registrado.',
  rejected: 'Esta indicação não gerou comissão.',
  cancelled: 'A comissão foi cancelada após conferência da reserva ou do pagamento.',
};
const standardAffiliateDestinations = [
  { key: 'home', label: 'Página inicial', path: '/' },
  { key: 'condominiums', label: 'Condomínios', path: '/condominios' },
];

function isAffiliateUser(value: unknown): value is AccountSession['user'] {
  if (!value || typeof value !== 'object') return false;
  const user = value as Record<string, unknown>;
  const metadata = user.user_metadata;
  return (
    typeof user.id === 'string' &&
    typeof user.email === 'string' &&
    typeof user.name === 'string' &&
    (typeof user.email_verified_at === 'string' || user.email_verified_at === null) &&
    (typeof user.phone === 'string' || user.phone === null) &&
    !!metadata &&
    typeof metadata === 'object' &&
    'full_name' in metadata &&
    typeof metadata.full_name === 'string'
  );
}

function authenticationErrorMessage(error: unknown, registering: boolean): string {
  if (error instanceof Error) {
    const message = error.message.toLocaleLowerCase('en-US');
    const name = error.name.toLocaleLowerCase('en-US');
    const status = 'status' in error && typeof error.status === 'number' ? error.status : null;

    if (
      name.includes('retryablefetch') ||
      status === 0 ||
      (status !== null && status >= 500) ||
      /failed to fetch|fetch failed|network|dns|timeout/.test(message)
    ) {
      return 'Não foi possível conectar ao serviço de login. Tente novamente mais tarde ou avise a Central.';
    }
  }

  return registering
    ? 'Não foi possível criar a conta. Confira os dados e tente novamente.'
    : 'Não foi possível entrar. Confira seu e-mail e senha.';
}

function ConversionRow({ item }: { item: Conversion }) {
  const propertyLabel = item.previewLabel || `Imóvel ${item.listing_id}`;
  const dates = `${new Date(`${item.check_in}T12:00:00`).toLocaleDateString('pt-BR')} a ${new Date(`${item.check_out}T12:00:00`).toLocaleDateString('pt-BR')}`;
  const status = commissionLabels[item.commission_status] || 'Em análise';

  return (
    <div className="affiliate-conversion">
      <div className="affiliate-conversion-main">
        <p className="affiliate-conversion-title">{propertyLabel}</p>
        <span className="affiliate-conversion-meta">Estadia: {dates}</span>
        {item.supplier === 'imobsys' && <span className="affiliate-conversion-meta">Fornecedor: ImobSys · ID do imóvel: {item.supplier_property_id || item.listing_id}</span>}
      </div>
      <div className="affiliate-conversion-status">
        <span className={`affiliate-commission-status status-${item.commission_status}`}>
          <i className="status-dot" />
          {status}
        </span>
        {item.approved_amount_cents !== null && (
          <strong>R$ {(item.approved_amount_cents / 100).toFixed(2).replace('.', ',')}</strong>
        )}
        <small>{bookingLabels[item.booking_status] || 'Reserva em andamento'}</small>
        {item.supplier === 'imobsys' && (
          <>
            <small>Valor base: {formatCurrency(item.base_amount_cents, 'BRL')} · Total cobrado: {formatCurrency(item.charged_amount_cents, 'BRL')}</small>
            <small>Pagamento: {partnerPaymentLabel(item.partner_payment_status, item.partner_payment_verified)}</small>
            {item.commission_status === 'review' && <small>Pagamento em revisão por suspeita de estorno ou reembolso. A comissão estimada está temporariamente indisponível.</small>}
            {item.estimated_commission_cents !== null && item.estimated_commission_cents !== undefined
              ? <small>Comissão estimada (3,5% do total cobrado): {formatCurrency(item.estimated_commission_cents, 'BRL')}</small>
              : item.commission_status !== 'review' && <small>Sem comissão disponível para pagamento recusado ou cancelado.</small>}
            <small>Repasse ImobSys pendente de homologação.</small>
          </>
        )}
        {item.stays_sync_state === 'current' && item.stays_status && (
          <small>Situação na Stays: {staysReservationLabels[item.stays_status] || 'Em análise'}</small>
        )}
        {item.stays_sync_state === 'review' && (
          <small>Situação da reserva em conferência.</small>
        )}
        <details className="affiliate-status-help">
          <summary>Sobre este status</summary>
          <p>{commissionExplanations[item.commission_status] || commissionExplanations.review}</p>
        </details>
      </div>
    </div>
  );
}

function partnerPaymentLabel(status: string | null | undefined, verified: boolean | null | undefined): string {
  if (verified) return 'Pago';
  if (status === 'payment_pending' || status === 'awaiting_payment') return 'Pendente';
  if (status === 'payment_rejected') return 'Recusado';
  if (status === 'payment_cancelled') return 'Cancelado';
  return 'Em conferência';
}

function formatCurrency(cents: number | null | undefined, currency: string): string {
  if (cents === null || cents === undefined) return 'indisponível';
  return new Intl.NumberFormat('pt-BR', { style: 'currency', currency }).format(cents / 100);
}

export function AffiliatePortal({ localPreview = false }: { localPreview?: boolean }) {
  const [session, setSession] = useState<AccountSession | null>(null);
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [fullName, setFullName] = useState('');
  const [registering, setRegistering] = useState(
    () => affiliateAuthMode() === 'signup',
  );
  const [recoveringPassword, setRecoveringPassword] = useState(() => affiliateAuthMode() === 'recovery');
  const [authBusy, setAuthBusy] = useState(false);
  const [needsEmailConfirmation, setNeedsEmailConfirmation] = useState(
    () => new URLSearchParams(window.location.search).get('verification') === 'invalid',
  );
  const [status, setStatus] = useState('loading');
  const [links, setLinks] = useState<Record<string, string>>({});
  const [generatingLinkId, setGeneratingLinkId] = useState<string | null>(null);
  const [listingLinkFeedback, setListingLinkFeedback] = useState<Record<string, LinkFeedback>>({});
  const listingLinkRequest = useRef<AbortController | null>(null);
  const [destinationUrl, setDestinationUrl] = useState('');
  const [destinationLinks, setDestinationLinks] = useState<Record<string, string>>({});
  const [destinationBusy, setDestinationBusy] = useState(false);
  const [properties, setProperties] = useState<Property[]>([]);
  const [search, setSearch] = useState('');
  const [propertySourceFilter, setPropertySourceFilter] = useState<PropertySourceFilter>('all');
  const [conversions, setConversions] = useState<Conversion[]>([]);
  const [clickDays, setClickDays] = useState<ClickDay[]>([]);
  const [clicksInRange, setClicksInRange] = useState(0);
  const [periodConversions, setPeriodConversions] = useState(0);
  const [approvedCommissionCents, setApprovedCommissionCents] = useState(0);
  const [clickRange, setClickRange] = useState<ClickRange>('30d');
  const [customClickTo, setCustomClickTo] = useState(() => dateInputValue(new Date()));
  const [customClickFrom, setCustomClickFrom] = useState(() => {
    const date = new Date();
    date.setDate(date.getDate() - 29);
    return dateInputValue(date);
  });
  const [nickname, setNickname] = useState('');
  const [conversionPage, setConversionPage] = useState(1);
  const [conversionFilters, setConversionFilters] = useState<ConversionFilters>({
    listingId: '',
    commissionStatus: '',
    from: '',
    to: '',
  });
  const [conversionMore, setConversionMore] = useState(false);
  const [message, setMessage] = useState('');
  const [application, setApplication] = useState<AffiliateApplication | null>(null);
  const [documentsRequired, setDocumentsRequired] = useState(false);
  const [activeTab, setActiveTab] = useState<PortalTab>(affiliateTabFromPath);
  const [schoolSearch, setSchoolSearch] = useState('');
  const [openSchoolTrack, setOpenSchoolTrack] = useState<string | null>(null);
  const [accountMenuOpen, setAccountMenuOpen] = useState(false);
  const [canManageAffiliateAdmin, setCanManageAffiliateAdmin] = useState(false);
  const accountMenuRef = useRef<HTMLDivElement>(null);
  const accountMenuTriggerRef = useRef<HTMLButtonElement>(null);
  const pageHeadingRef = useRef<HTMLHeadingElement>(null);
  const activeToken = useRef<string | null>(null);
  const loadVersion = useRef(0);
  const visibleProperties = properties.filter((property) => {
    const isImobSys = property.id.startsWith('imobsys-crcn-') || property.dataSource === 'imobsys-live';
    const matchesSource = propertySourceFilter === 'all'
      || (propertySourceFilter === 'imobsys' ? isImobSys : !isImobSys);
    const matchesSearch = `${property.title || property.name || ''} ${property.id}`
      .toLocaleLowerCase('pt-BR')
      .includes(search.trim().toLocaleLowerCase('pt-BR'));

    return matchesSource && matchesSearch;
  });
  const displayedConversions = conversions.filter((item) => {
    if (conversionFilters.listingId && item.listing_id !== conversionFilters.listingId) return false;
    if (conversionFilters.commissionStatus && item.commission_status !== conversionFilters.commissionStatus) return false;
    if (conversionFilters.from && item.check_in < conversionFilters.from) return false;
    if (conversionFilters.to && item.check_in > conversionFilters.to) return false;
    return true;
  });
  const hasConversionFilters = Object.values(conversionFilters).some(Boolean);
  const clickBounds = clickDateBounds(clickRange, customClickFrom, customClickTo);
  const isClickRangeReady = clickRange !== 'custom' || Boolean(
    clickBounds.from && clickBounds.to && clickBounds.from <= clickBounds.to,
  );
  const displayedClickDays = localPreview
    ? previewClickDays(clickRange, customClickFrom, customClickTo)
    : clickDays;
  const chartDays = isClickRangeReady
    ? fillClickDays(
        displayedClickDays,
        clickRange === 'all' ? (displayedClickDays[0]?.date ?? '') : (clickBounds.from ?? ''),
        clickBounds.to,
      )
    : [];
  const dashboardClicks = localPreview
    ? chartDays.reduce((total, day) => total + day.clicks, 0)
    : clicksInRange;
  const dashboardConversions = localPreview
    ? Math.round(dashboardClicks * 0.042)
    : periodConversions;
  const dashboardApprovedCents = localPreview ? 48600 : approvedCommissionCents;
  const conversionRate = dashboardClicks > 0 ? (dashboardConversions / dashboardClicks) * 100 : 0;

  useEffect(() => {
    const restoreLocation = () => {
      setActiveTab(affiliateTabFromPath());
      const mode = affiliateAuthMode();
      setRegistering(mode === 'signup');
      setRecoveringPassword(mode === 'recovery');
    };
    window.addEventListener('popstate', restoreLocation);
    return () => window.removeEventListener('popstate', restoreLocation);
  }, []);

  useEffect(() => {
    if (!accountMenuOpen) return;

    const closeOnOutsidePointer = (event: PointerEvent) => {
      if (!accountMenuRef.current?.contains(event.target as Node)) {
        setAccountMenuOpen(false);
      }
    };
    const closeOnEscape = (event: KeyboardEvent) => {
      if (event.key !== 'Escape') return;
      setAccountMenuOpen(false);
      accountMenuTriggerRef.current?.focus();
    };

    document.addEventListener('pointerdown', closeOnOutsidePointer);
    document.addEventListener('keydown', closeOnEscape);
    return () => {
      document.removeEventListener('pointerdown', closeOnOutsidePointer);
      document.removeEventListener('keydown', closeOnEscape);
    };
  }, [accountMenuOpen]);
  useEffect(() => {
    if (localPreview) {
      setStatus('approved');
      setNickname('afiliado-demo-local');
      setProperties(localPreviewProperties);
      setConversions(localPreviewConversions);
      return;
    }

    let isCurrent = true;
    void ensureCsrfCookie()
      .then(() => apiFetch('/api/auth/user', { cache: 'no-store' }))
      .then(async (response) => {
        if (!response.ok) return null;
        const result: unknown = await response.json();
        if (!result || typeof result !== 'object' || !('user' in result)) return null;
        const user = (result as { user: unknown }).user;
        return isAffiliateUser(user) ? user : null;
      })
      .then((user) => {
        if (!isCurrent) return;
        activeToken.current = user?.id ?? null;
        setSession(user ? { user } : null);
        setStatus(user ? 'loading' : 'login');
        })
      .catch(() => {
        if (!isCurrent) return;
        setStatus('unavailable');
        });

    return () => {
      isCurrent = false;
    };
  }, [localPreview]);

  useEffect(() => {
    const identityId = session?.user.id;
    if (!identityId || localPreview) {
      setCanManageAffiliateAdmin(false);
      return;
    }

    let isCurrent = true;
    setCanManageAffiliateAdmin(false);
    void apiFetch('/api/owner/admin/status')
      .then(async (response) => (response.ok ? response.json() : null))
      .then((data) => {
        if (isCurrent && activeToken.current === identityId) {
          setCanManageAffiliateAdmin(data?.canManagePayments === true);
        }
      })
      .catch(() => {
        if (isCurrent) setCanManageAffiliateAdmin(false);
      });

    return () => {
      isCurrent = false;
    };
  }, [session?.user.id, localPreview]);

  const load = useCallback(
    async (identityId: string) => {
      const version = ++loadVersion.current;
      const clickQuery = new URLSearchParams({
        page: String(conversionPage),
        ...(conversionFilters.listingId ? { listingId: conversionFilters.listingId } : {}),
        ...(conversionFilters.commissionStatus ? { commissionStatus: conversionFilters.commissionStatus } : {}),
        ...(conversionFilters.from ? { from: conversionFilters.from } : {}),
        ...(conversionFilters.to ? { to: conversionFilters.to } : {}),
        ...(isClickRangeReady && clickBounds.from ? { clickFrom: clickBounds.from } : {}),
        ...(isClickRangeReady && clickBounds.to ? { clickTo: clickBounds.to } : {}),
      });
      try {
        const response = await apiFetch('/api/affiliate/access');
        const data = await response.json();
        if (activeToken.current !== identityId || version !== loadVersion.current) return;
        if (!response.ok || !data.success)
          throw new Error('Não foi possível consultar seu acesso.');
        const submitted = data.application;
        setApplication(submitted?.profileType === 'individual' || submitted?.profileType === 'company'
          ? {
              profileType: submitted.profileType,
              companyName: typeof submitted.companyName === 'string' ? submitted.companyName : null,
              promotionChannel: typeof submitted.promotionChannel === 'string' ? submitted.promotionChannel : null,
              documentsCurrent: submitted.documentsCurrent === true,
            }
          : null);
        setDocumentsRequired(data.documentsRequired === true);
        setStatus(data.status);
        setNickname(typeof data.nickname === 'string' ? data.nickname : '');
        if (data.status !== 'approved') return;
        const [catalogResponse, dashboardResponse] = await Promise.all([
          apiFetch('/api/affiliate/catalog'),
          apiFetch(`/api/affiliate/dashboard?${clickQuery.toString()}`),
        ]);
        if (!catalogResponse.ok || !dashboardResponse.ok)
          throw new Error('Não foi possível carregar os dados.');
        const [catalog, dashboard] = await Promise.all([
          catalogResponse.json(),
          dashboardResponse.json(),
        ]);
        if (activeToken.current !== identityId || version !== loadVersion.current) return;
        setProperties(Array.isArray(catalog.data) ? catalog.data : []);
        setConversions(Array.isArray(dashboard.conversions) ? dashboard.conversions : []);
        if (isClickRangeReady) {
          setClickDays(Array.isArray(dashboard.clicksByDay) ? dashboard.clicksByDay.filter(isClickDay) : []);
          setClicksInRange(Number.isSafeInteger(dashboard.clicksInRange) ? dashboard.clicksInRange : 0);
          setPeriodConversions(Number.isSafeInteger(dashboard.periodConversions) ? dashboard.periodConversions : 0);
        } else {
          setClickDays([]);
          setClicksInRange(0);
          setPeriodConversions(0);
        }
        setApprovedCommissionCents(Number.isSafeInteger(dashboard.approvedCommissionCents) ? dashboard.approvedCommissionCents : 0);
        setConversionMore(dashboard.hasMore === true);
      } catch {
        if (activeToken.current !== identityId || version !== loadVersion.current) return;
        setStatus('error');
        setMessage('Não foi possível carregar os dados. Tente novamente.');
      }
    },
    [conversionPage, conversionFilters, clickBounds.from, clickBounds.to, isClickRangeReady],
  );

  useEffect(() => {
    if (session?.user.id) void load(session.user.id);
    return () => {
      loadVersion.current += 1;
    };
  }, [session?.user.id, load]);

  useEffect(() => {
    const identityId = session?.user.id;
    if (!identityId || localPreview || status !== 'approved') return;
    const refreshWhenVisible = () => {
      if (document.visibilityState === 'visible') void load(identityId);
    };
    const timer = window.setInterval(refreshWhenVisible, 60_000);
    document.addEventListener('visibilitychange', refreshWhenVisible);
    return () => {
      window.clearInterval(timer);
      document.removeEventListener('visibilitychange', refreshWhenVisible);
    };
  }, [session?.user.id, localPreview, status, load]);

  async function login(event: FormEvent) {
    event.preventDefault();
    setAuthBusy(true);
    setMessage('');
    const normalizedEmail = email.trim().toLowerCase();
    try {
      await ensureCsrfCookie();
      const endpoint = recoveringPassword
        ? '/api/auth/forgot-password'
        : registering
          ? '/api/auth/register'
          : '/api/auth/login';
      const body = recoveringPassword
        ? { email: normalizedEmail }
        : registering
          ? {
              name: fullName.trim(),
              email: normalizedEmail,
              password,
              password_confirmation: password,
            }
          : { email: normalizedEmail, password };
      const response = await apiFetch(endpoint, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify(body),
      });
      const result: unknown = await response.json();
      if (!result || typeof result !== 'object') throw new Error();
      const data = result as { user?: unknown; message?: string; code?: string };
      if (!response.ok) {
        setNeedsEmailConfirmation(data.code === 'email_not_confirmed');
        throw new Error(data.message || 'Não foi possível concluir esta ação.');
      }

      setPassword('');
      if (recoveringPassword) {
        setMessage(data.message || 'Se houver uma conta com esse e-mail, enviaremos um link para redefinir a senha.');
        return;
      }
      if (registering) {
        setNeedsEmailConfirmation(true);
        window.history.replaceState(window.history.state, '', '/afiliados/entrar');
        setRegistering(false);
        setMessage(data.message || 'Enviamos um link de confirmação para seu e-mail.');
        return;
      }
      if (!isAffiliateUser(data.user)) throw new Error('Não foi possível iniciar sua sessão.');
      activeToken.current = data.user.id;
      setSession({ user: data.user });
      setStatus('loading');
    } catch (error) {
      setPassword('');
      setMessage(error instanceof Error && error.message
        ? error.message
        : authenticationErrorMessage(error, registering));
    } finally {
      setAuthBusy(false);
    }
  }

  async function resendConfirmation() {
    if (!email.trim()) {
      setMessage('Informe seu e-mail para solicitar a confirmação.');
      return;
    }
    setAuthBusy(true);
    setMessage('');
    try {
      const response = await apiFetch('/api/auth/request-verification', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({ email: email.trim().toLowerCase() }),
      });
      const result = await response.json();
      if (!response.ok) throw new Error(result.message);
      setMessage(result.message);
    } catch {
      setMessage('Não foi possível solicitar a confirmação agora. Confira o e-mail e tente novamente.');
    } finally {
      setAuthBusy(false);
    }
  }

  async function sendProfilePasswordReset() {
    const accountEmail = session?.user.email;
    if (!accountEmail || localPreview) return;

    setAuthBusy(true);
    setMessage('');
    try {
      await ensureCsrfCookie();
      const response = await apiFetch('/api/auth/forgot-password', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({ email: accountEmail }),
      });
      const result = await response.json();
      if (!response.ok) throw new Error();
      setMessage(result.message || 'Se houver uma conta com esse e-mail, enviaremos um link para redefinir a senha.');
    } catch {
      setMessage('Não foi possível solicitar a redefinição agora. Tente novamente.');
    } finally {
      setAuthBusy(false);
    }
  }

  function openTab(tab: PortalTab) {
    const url = new URL(window.location.href);
    url.pathname = affiliateTabPaths[tab];
    url.searchParams.delete('cadastro');
    if (localPreview) url.searchParams.set('preview', 'affiliate');
    window.history.pushState(window.history.state, '', url);
    setActiveTab(tab);
    setAccountMenuOpen(false);
    pageHeadingRef.current?.focus({ preventScroll: true });
    window.scrollTo({ top: 0 });
  }

  async function signOut() {
    try {
      const response = await apiFetch('/api/auth/logout', { method: 'POST' });
      if (!response.ok) throw new Error();
      activeToken.current = null;
      setSession(null);
      setStatus('login');
      listingLinkRequest.current?.abort();
      setLinks({});
      setListingLinkFeedback({});
      setDestinationLinks({});
      setDestinationUrl('');
      setProperties([]);
      setConversions([]);
      setConversionPage(1);
      setConversionMore(false);
      setCanManageAffiliateAdmin(false);
      setActiveTab('overview');
    } catch {
      setMessage('Não foi possível encerrar a sessão. Tente novamente.');
    }
  }

  async function generateLink(id: string) {
    if (listingLinkRequest.current || (!session && !localPreview)) return;

    const request = new AbortController();
    const identityId = session?.user.id;
    listingLinkRequest.current = request;
    setGeneratingLinkId(id);
    setListingLinkFeedback((current) => ({ ...current, [id]: { text: '' } }));
    try {
      let link = `${window.location.origin}/a/preview-${encodeURIComponent(id.toLowerCase())}`;
      if (!localPreview) {
        const response = await apiFetch(`/api/affiliate/links/${encodeURIComponent(id)}`, {
          method: 'POST',
          headers: { Accept: 'application/json' },
          signal: request.signal,
        });
        const data = await response.json();
        if (!response.ok || typeof data.shortUrl !== 'string') throw new Error();
        const shortUrl = new URL(data.shortUrl, window.location.origin);
        if (shortUrl.origin !== window.location.origin || !/^\/a\/(?:[A-Za-z0-9]{5}|[A-Za-z0-9]{24})$/.test(shortUrl.pathname)) {
          throw new Error();
        }
        link = shortUrl.toString();
      }

      if (request.signal.aborted || (!localPreview && activeToken.current !== identityId)) return;

      setLinks((current) => ({ ...current, [id]: link }));
      setListingLinkFeedback((current) => ({
        ...current,
        [id]: { text: 'Link criado. Toque em Copiar link para compartilhar.' },
      }));
    } catch {
      if (request.signal.aborted || activeToken.current !== identityId) return;

      setListingLinkFeedback((current) => ({
        ...current,
        [id]: { text: 'Não foi possível criar o link. Tente novamente.', error: true },
      }));
    } finally {
      listingLinkRequest.current = null;
      setGeneratingLinkId(null);
    }
  }

  async function copyListingLink(id: string, link: string) {
    const identityId = activeToken.current;
    let feedback: LinkFeedback;
    try {
      await navigator.clipboard.writeText(link);
      feedback = { text: 'Link copiado. Você já pode compartilhar.' };
    } catch {
      feedback = { text: 'Não foi possível copiar automaticamente. Selecione e copie o endereço acima.', error: true };
    }

    if (activeToken.current === identityId) {
      setListingLinkFeedback((current) => ({ ...current, [id]: feedback }));
    }
  }

  async function generateDestinationLink(destination: string, key: string, copyOnSuccess = false) {
    setMessage('');
    setDestinationBusy(true);
    try {
      let shortUrl: string;
      if (localPreview) {
        shortUrl = `${window.location.origin}/a/preview-${key.replace(/[^a-z0-9]+/gi, '-').toLowerCase()}`;
      } else {
        if (!session) throw new Error();
        const response = await apiFetch('/api/affiliate/links', {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
          },
          body: JSON.stringify({ destinationUrl: destination }),
        });
        const data = await response.json();
        if (!response.ok || typeof data.shortUrl !== 'string') {
          if (data.code === 'listing_not_available') {
            throw new Error('Este imóvel não está disponível para divulgação.');
          }
          throw new Error('Confira se o endereço pertence ao site e tente novamente.');
        }
        const parsed = new URL(data.shortUrl, window.location.origin);
        if (parsed.origin !== window.location.origin || !/^\/a\/(?:[A-Za-z0-9]{5}|[A-Za-z0-9]{24})$/.test(parsed.pathname)) {
          throw new Error();
        }
        shortUrl = parsed.toString();
      }

      setDestinationLinks((current) => ({ ...current, [key]: shortUrl }));
      if (copyOnSuccess) {
        await navigator.clipboard.writeText(shortUrl);
        setMessage('Link de afiliado copiado.');
      }
    } catch (error) {
      setMessage(error instanceof Error && error.message ? error.message : 'Não foi possível gerar o link. Confira o endereço e tente novamente.');
    } finally {
      setDestinationBusy(false);
    }
  }

  return (
    <main className="affiliate-shell">
      <div className="affiliate-wrap">
        <header className="affiliate-site-header">
          <div className="affiliate-site-header-inner">
            <a
              className="affiliate-site-logo"
              href="/"
              aria-label="Central de Reservas Caldas Novas, página inicial"
            >
              <LogoCRCN size="md" variant="light" responsiveText />
            </a>
            <div className="affiliate-site-account" ref={accountMenuRef}>
              <button
                ref={accountMenuTriggerRef}
                type="button"
                className="affiliate-site-account-pill"
                aria-label="Abrir menu do perfil de afiliado"
                aria-expanded={accountMenuOpen}
                aria-controls="affiliate-account-menu"
                onClick={() => setAccountMenuOpen((open) => !open)}
              >
                <span className="affiliate-site-account-icon">
                  <UserRound size={17} aria-hidden="true" />
                </span>
                <span className="affiliate-site-account-label">Minha Conta</span>
                <ChevronDown
                  size={15}
                  aria-hidden="true"
                  className={accountMenuOpen ? 'is-open' : ''}
                />
              </button>
              {accountMenuOpen && (
                <div className="affiliate-account-menu" id="affiliate-account-menu">
                  <div className="affiliate-account-menu-heading">
                    <span className="affiliate-account-menu-avatar">
                      {nickname.slice(0, 1).toUpperCase() || 'A'}
                    </span>
                    <span>
                      <strong>{nickname || 'Meu perfil'}</strong>
                      <small>Perfil de afiliado</small>
                    </span>
                  </div>
                  <div className="affiliate-account-menu-footer">
                    {status === 'approved' && (
                      <button
                        type="button"
                        onClick={() => openTab('profile')}
                      >
                        <Settings size={17} aria-hidden="true" />
                        Configurações do perfil
                      </button>
                    )}
                    {status === 'approved' && canManageAffiliateAdmin && (
                      <button type="button" onClick={() => openTab('admin')}>
                        <Settings size={17} aria-hidden="true" />
                        Administração
                      </button>
                    )}
                    {session && (
                      <button type="button" onClick={() => void signOut()}>
                        <LogOut size={17} aria-hidden="true" />
                        Sair da conta
                      </button>
                    )}
                  </div>
                </div>
              )}
            </div>
          </div>
        </header>
        {localPreview && (
          <div role="status" className="affiliate-notice">
            Prévia local do afiliado. Imóveis são fictícios. Cliques, links, reservas e comissões
            não são reais.
          </div>
        )}
        {message && (
          <p role="status" className="affiliate-notice">
            {message}
          </p>
        )}
        {status === 'loading' && (
          <p role="status" className="affiliate-state-card">
            Carregando seu portal…
          </p>
        )}
        {status === 'unavailable' && (
          <p role="status" className="affiliate-notice">
            O acesso está temporariamente indisponível.
          </p>
        )}
        {status === 'login' && (
          <section className="affiliate-auth-card">
            <div className="affiliate-auth-intro">
              <span className="affiliate-auth-icon">
                <Link2 size={20} aria-hidden="true" />
              </span>
              <p className="affiliate-kicker">Sua próxima indicação começa aqui</p>
              <h2>
                {recoveringPassword
                  ? 'Recuperar senha'
                  : registering
                    ? 'Crie sua conta de afiliado'
                    : 'Entre no seu portal'}
              </h2>
              <p>
                {recoveringPassword
                  ? 'Informe seu e-mail para receber um link de recuperação.'
                  : registering
                    ? 'Crie sua conta para solicitar acesso ao programa.'
                    : 'Acesse com o e-mail e a senha da sua conta da Central.'}
              </p>
            </div>
            {new URLSearchParams(window.location.search).get('verification') === 'invalid' && (
              <p role="status">O link de confirmação expirou ou é inválido. Informe seu e-mail abaixo e solicite um novo link.</p>
            )}
            <form onSubmit={login} className="affiliate-auth-form">
              {registering && !recoveringPassword && (
                <label>
                  Nome completo
                  <input
                    className="affiliate-input"
                    autoComplete="name"
                    value={fullName}
                    onChange={(e) => setFullName(e.target.value)}
                    required
                  />
                </label>
              )}
              <label>
                E-mail
                <input
                  className="affiliate-input"
                  autoComplete="email"
                  type="email"
                  value={email}
                  onChange={(e) => setEmail(e.target.value)}
                  required
                />
              </label>
              {!recoveringPassword && (
                <label>
                  Senha
                  <input
                    className="affiliate-input"
                    autoComplete={registering ? 'new-password' : 'current-password'}
                    type="password"
                    value={password}
                    onChange={(e) => setPassword(e.target.value)}
                    required
                  />
                </label>
              )}
              {!registering && !recoveringPassword && (
                <button
                  className="affiliate-text-button affiliate-forgot-password"
                  type="button"
                  onClick={() => {
                    window.history.pushState(window.history.state, '', '/afiliados/recuperar-senha');
                    setRecoveringPassword(true);
                    setMessage('');
                    setPassword('');
                  }}
                >
                  Esqueci minha senha
                </button>
              )}
              <button className="affiliate-primary" type="submit" disabled={authBusy}>
                {authBusy
                  ? 'Aguarde…'
                  : recoveringPassword
                    ? 'Enviar link de recuperação'
                    : registering
                      ? 'Criar conta'
                      : 'Entrar'}
              </button>
              <div className="affiliate-auth-switch">
                {!recoveringPassword && <span>{registering ? 'Já tem conta?' : 'Ainda não tem conta?'}</span>}
                <button
                className="affiliate-text-button"
                type="button"
                onClick={() => {
                  if (recoveringPassword) {
                    window.history.pushState(window.history.state, '', '/afiliados/entrar');
                    setRecoveringPassword(false);
                    setMessage('');
                    return;
                  }
                  window.history.pushState(window.history.state, '', registering ? '/afiliados/entrar' : '/afiliados/cadastro');
                  setRegistering(!registering);
                  setNeedsEmailConfirmation(false);
                  setMessage('');
                  setPassword('');
                }}
              >
                {recoveringPassword
                  ? 'Voltar para entrar'
                  : registering
                    ? 'Já tenho conta'
                    : 'Criar conta'}
                </button>
              </div>
            </form>
            {needsEmailConfirmation && !registering && !recoveringPassword && (
              <details className="affiliate-auth-help" open>
                <summary>Não recebeu o e-mail de confirmação?</summary>
                <p>Informe seu e-mail acima e peça um novo link.</p>
                <button className="affiliate-text-button" type="button" disabled={authBusy} onClick={resendConfirmation}>
                  Enviar novo e-mail
                </button>
              </details>
            )}
            <a href="/programa-de-afiliados" className="affiliate-auth-program-link">Conheça o programa de afiliados</a>
          </section>
        )}
        {session && (status === 'none' || status === 'pending') && (
          <AffiliateApplicationForm
            key={session.user.id}
            application={application}
            documentsRequired={documentsRequired}
            applicantName={session.user.name || 'Titular da conta'}
            email={session.user.email}
            onSubmitted={() => load(session.user.id)}
          />
        )}
        {['suspended', 'rejected'].includes(status) && (
          <section className="affiliate-state-card">
            <span className="affiliate-state-icon is-pending">
              <MousePointer2 size={21} aria-hidden="true" />
            </span>
            <h2>Não foi possível liberar seu acesso</h2>
            <p>Entre em contato com a Central para entender a situação da sua solicitação.</p>
          </section>
        )}
        {status === 'error' && session && (
          <button
            className="affiliate-primary"
            type="button"
            onClick={() => void load(session.user.id)}
          >
            Tentar novamente
          </button>
        )}
        {status === 'approved' && (
          <>
            <div className="affiliate-workspace">
              <nav className="affiliate-nav" aria-label="Navegação do afiliado">
                {portalNavigation.map(([tab, label, Icon]) => (
                  <button
                    key={tab}
                    type="button"
                    aria-current={activeTab === tab ? 'page' : undefined}
                    className={activeTab === tab ? 'is-active' : undefined}
                    onClick={() => openTab(tab)}
                  >
                    <Icon size={18} aria-hidden="true" />
                    {label}
                  </button>
                ))}
              </nav>
              <div className="affiliate-page">
                <header className="affiliate-page-heading">
                  <div>
                    <p className="affiliate-kicker">Área do afiliado</p>
                    <h1 tabIndex={-1} ref={pageHeadingRef}>
                      {portalNavigation.find(([tab]) => tab === activeTab)?.[1] ??
                        (activeTab === 'admin' ? 'Administração' : activeTab === 'school' ? 'Escola do Afiliado' : 'Minha conta')}
                    </h1>
                    <p>
                      {activeTab === 'overview'
                        ? 'Acompanhe os cliques, as reservas e o resultado dos seus links.'
                        : activeTab === 'links'
                          ? 'Encontre um imóvel, gere seu link e compartilhe com seu público.'
                          : activeTab === 'commissions'
                            ? 'Acompanhe suas reservas atribuídas e o andamento das comissões.'
                            : activeTab === 'finance'
                              ? 'Consulte suas comissões aprovadas e acompanhe a situação por reserva.'
                              : activeTab === 'admin'
                                ? 'Gerencie as operações internas do programa de afiliados.'
                                : activeTab === 'school'
                                  ? 'Aprenda a divulgar hospedagens e acompanhar suas indicações.'
                                  : 'Confira os dados da sua conta e as opções de segurança.'}
                    </p>
                  </div>
                </header>

                {activeTab === 'overview' && (
                  <>
                    <section className="affiliate-card affiliate-start">
                      <div>
                        <h2>Divulgue uma hospedagem</h2>
                        <p>Escolha um imóvel, crie seu link de indicação e compartilhe.</p>
                      </div>
                      <div className="affiliate-start-actions">
                        <button className="affiliate-primary" type="button" onClick={() => openTab('links')}>
                          <Link2 size={17} aria-hidden="true" />
                          Criar link de imóvel
                        </button>
                        <button className="affiliate-text-button" type="button" onClick={() => openTab('school')}>
                          Escola do Afiliado
                        </button>
                      </div>
                    </section>
                    <section className="affiliate-metrics" aria-label="Resumo de atividade">
                      <article className="affiliate-metric">
                        <span>
                          <MousePointer2 size={17} aria-hidden="true" />
                          Cliques no período
                        </span>
                        <strong>{dashboardClicks.toLocaleString('pt-BR')}</strong>
                        <small>{clickRangeOptions.find((option) => option.value === clickRange)?.label}</small>
                      </article>
                      <article className="affiliate-metric">
                        <span>
                          <ClipboardList size={17} aria-hidden="true" />
                          Reservas atribuídas
                        </span>
                        <strong>{dashboardConversions.toLocaleString('pt-BR')}</strong>
                        <small>Conversões registradas no período</small>
                      </article>
                      <article className="affiliate-metric">
                        <span>
                          <ChartNoAxesCombined size={17} aria-hidden="true" />
                          Taxa estimada
                        </span>
                        <strong>{dashboardClicks > 0 ? `${conversionRate.toFixed(1).replace('.', ',')}%` : '—'}</strong>
                        <small>Reservas atribuídas ÷ cliques</small>
                      </article>
                      <article className="affiliate-metric affiliate-metric-commission">
                        <span>
                          <BadgeDollarSign size={17} aria-hidden="true" />
                          Comissões liberadas
                        </span>
                        <strong>{`R$ ${(dashboardApprovedCents / 100).toFixed(2).replace('.', ',')}`}</strong>
                        <small>Estadias concluídas, acumulado</small>
                      </article>
                    </section>
                    <section className="affiliate-card affiliate-clicks-card">
                      <div className="affiliate-card-head affiliate-clicks-card-head">
                        <div>
                          <h3>Cliques ao longo do tempo</h3>
                          <p className="affiliate-card-subtitle">
                            Acompanhe quando seus links recebem acessos.
                          </p>
                        </div>
                        <label className="affiliate-range-control">
                          <span>Período</span>
                          <select value={clickRange} onChange={(event) => setClickRange(event.target.value as ClickRange)}>
                            {clickRangeOptions.map((option) => (
                              <option key={option.value} value={option.value}>{option.label}</option>
                            ))}
                          </select>
                        </label>
                      </div>
                      {clickRange === 'custom' && (
                        <div className="affiliate-custom-range">
                          <label>
                            <span>De</span>
                            <input type="date" value={customClickFrom} max={customClickTo || dateInputValue(new Date())} onChange={(event) => setCustomClickFrom(event.target.value)} />
                          </label>
                          <label>
                            <span>Até</span>
                            <input type="date" value={customClickTo} min={customClickFrom || undefined} max={dateInputValue(new Date())} onChange={(event) => setCustomClickTo(event.target.value)} />
                          </label>
                          {!isClickRangeReady && <p role="alert">Escolha um período válido.</p>}
                        </div>
                      )}
                      {isClickRangeReady ? (
                        <ClickTrendChart days={chartDays} />
                      ) : (
                        <p className="affiliate-chart-empty">Defina as datas para visualizar os cliques.</p>
                      )}
                    </section>
                    <section className="affiliate-card affiliate-recent">
                      <div className="affiliate-card-head">
                        <div>
                          <h3>Atividade recente</h3>
                          <p className="affiliate-card-subtitle">
                            Reservas atribuídas aos seus links.
                          </p>
                        </div>
                        <button
                          className="affiliate-text-button"
                          type="button"
                          onClick={() => openTab('commissions')}
                        >
                          Ver todas as reservas
                        </button>
                      </div>
                      {conversions.slice(0, 3).map((item, index) => (
                        <ConversionRow key={`${item.listing_id}-${index}`} item={item} />
                      ))}
                      {conversions.length === 0 && (
                        <p className="affiliate-empty">
                          Quando houver reservas atribuídas, você poderá acompanhá-las aqui.
                        </p>
                      )}
                    </section>
                  </>
                )}

                {activeTab === 'links' && (
                  <>
                    <details className="affiliate-card affiliate-other-links">
                      <summary>Outras opções de link</summary>
                      <section className="affiliate-card affiliate-create-link-card">
                        <div className="affiliate-card-head">
                          <div>
                            <h3>Link para outra página</h3>
                            <p className="affiliate-card-subtitle">
                              Cole o endereço de uma página pública do site para criar um link de indicação.
                            </p>
                          </div>
                        </div>
                        <div className="affiliate-destination-form">
                          <label className="affiliate-destination-input">
                            <span>Endereço da página</span>
                            <input
                              className="affiliate-input"
                              type="url"
                              inputMode="url"
                              placeholder="https://centraldereservascaldas.com/condominios"
                              value={destinationUrl}
                              onChange={(event) => {
                                setDestinationUrl(event.target.value);
                                setDestinationLinks((current) => ({ ...current, custom: '' }));
                              }}
                            />
                          </label>
                          <button
                            className="affiliate-primary"
                            type="button"
                            disabled={!destinationUrl.trim() || destinationBusy}
                            onClick={() => void generateDestinationLink(destinationUrl.trim(), 'custom')}
                          >
                            <Link2 size={16} aria-hidden="true" />
                            {destinationBusy ? 'Gerando…' : 'Criar link de indicação'}
                          </button>
                        </div>
                        <p className="affiliate-destination-help">Aceitamos páginas públicas deste site. Endereços de outros sites não são permitidos.</p>
                        {destinationLinks.custom && (
                          <div className="affiliate-linkbox affiliate-destination-result">
                            <input aria-label="Link de indicação da página informada" readOnly value={destinationLinks.custom} />
                            <button className="affiliate-secondary" type="button" onClick={() => void navigator.clipboard.writeText(destinationLinks.custom).then(() => setMessage('Link copiado.')).catch(() => setMessage('Selecione e copie o link.'))}>
                              <Copy size={15} aria-hidden="true" />
                              Copiar link
                            </button>
                          </div>
                        )}
                      </section>

                      <section className="affiliate-card affiliate-standard-links">
                        <div className="affiliate-card-head">
                          <div>
                            <h3>Links prontos</h3>
                            <p className="affiliate-card-subtitle">Crie e copie links para as páginas mais usadas.</p>
                          </div>
                        </div>
                        <div className="affiliate-standard-link-grid">
                          {standardAffiliateDestinations.map((destination) => (
                            <article className="affiliate-standard-link" key={destination.key}>
                              <div>
                                <strong>{destination.label}</strong>
                                <small>{destination.path}</small>
                              </div>
                              {destinationLinks[destination.key] ? (
                                <div className="affiliate-linkbox">
                                  <input aria-label={`Link de indicação de ${destination.label}`} readOnly value={destinationLinks[destination.key]} />
                                  <button className="affiliate-secondary" type="button" onClick={() => void navigator.clipboard.writeText(destinationLinks[destination.key]).then(() => setMessage('Link copiado.')).catch(() => setMessage('Selecione e copie o link.'))}>
                                    <Copy size={15} aria-hidden="true" /> Copiar link
                                  </button>
                                </div>
                              ) : (
                                <button className="affiliate-secondary" type="button" disabled={destinationBusy} onClick={() => void generateDestinationLink(destination.path, destination.key, true)}>
                                  <Copy size={15} aria-hidden="true" /> Criar e copiar link
                                </button>
                              )}
                            </article>
                          ))}
                        </div>
                      </section>
                    </details>
                    <section id="affiliate-listings" className="affiliate-card">
                      <div className="affiliate-card-head">
                        <div>
                          <h2>Escolha um imóvel</h2>
                          <p className="affiliate-card-subtitle">
                            Busque pelo nome ou código para criar um link de divulgação.
                          </p>
                        </div>
                      </div>
                      <label className="affiliate-filter-field">
                        <span>Buscar imóvel</span>
                        <input
                          className="affiliate-search"
                          type="search"
                          placeholder="Buscar por nome ou código do imóvel"
                          value={search}
                          onChange={(e) => setSearch(e.target.value)}
                        />
                      </label>
                      <label className="affiliate-filter-field" style={{ maxWidth: 280, marginTop: 10 }}>
                        <span>Origem do imóvel</span>
                        <select
                          aria-label="Filtrar imóveis por origem"
                          value={propertySourceFilter}
                          onChange={(event) => setPropertySourceFilter(event.target.value as PropertySourceFilter)}
                        >
                          <option value="all">Todas as origens</option>
                          <option value="stays">Imóveis próprios</option>
                          <option value="imobsys">ImobSys</option>
                        </select>
                      </label>
                      {properties.length === 0 && (
                        <p className="affiliate-empty">Nenhum imóvel disponível no catálogo agora.</p>
                      )}
                      {properties.length > 0 && visibleProperties.length === 0 && (
                        <p className="affiliate-empty">Nenhum imóvel encontrado. Tente outro nome ou limpe os filtros.</p>
                      )}
                      <ul className="affiliate-listing-grid">
                        {visibleProperties.map((property) => {
                          const id = property.id;
                          const link = links[id];
                          const feedback = listingLinkFeedback[id];
                          return (
                            <li key={id} className="affiliate-listing">
                              {property.images?.[0] && (
                                <img src={property.images[0]} alt="" loading="lazy" className="" />
                              )}
                              <div className="affiliate-listing-body">
                                <p className="affiliate-listing-title">
                                  {property.title || property.name || id}
                                </p>
                                <p className="affiliate-property-note">
                                  {id.startsWith('imobsys-crcn-') || property.dataSource === 'imobsys-live'
                                    ? 'Origem: ImobSys'
                                    : 'Origem: imóvel próprio'}
                                </p>
                                <p className="affiliate-property-note">
                                  Preço e disponibilidade são confirmados no site.
                                </p>
                                <div className="affiliate-listing-link">
                                  {link && (
                                    <input
                                      className="affiliate-input"
                                      aria-label={`Link de indicação de ${property.title || property.name || id}`}
                                      readOnly
                                      value={link}
                                      onFocus={(event) => event.currentTarget.select()}
                                    />
                                  )}
                                  <button
                                    className="affiliate-primary"
                                    type="button"
                                    disabled={!link && generatingLinkId !== null}
                                    onClick={() => void (link ? copyListingLink(id, link) : generateLink(id))}
                                  >
                                    {link ? <Copy size={16} aria-hidden="true" /> : <Link2 size={16} aria-hidden="true" />}
                                    {link ? 'Copiar link' : generatingLinkId === id ? 'Criando link…' : 'Criar link'}
                                  </button>
                                  <div className="affiliate-link-feedback" data-error={feedback?.error} role="status">
                                    {feedback?.text}
                                  </div>
                                </div>
                              </div>
                            </li>
                          );
                        })}
                      </ul>
                    </section>
                  </>
                )}

                {activeTab === 'school' && (
                  <section className="affiliate-school" aria-label="Conteúdo educativo para afiliados">
                    <div className="affiliate-school-intro">
                      <div className="affiliate-school-intro-icon">
                        <GraduationCap size={28} aria-hidden="true" />
                      </div>
                      <div>
                        <p className="affiliate-school-eyebrow">Aprenda no seu ritmo</p>
                        <h3>Boas recomendações começam com informação.</h3>
                        <p>Conteúdo direto para você criar links, divulgar hospedagens e entender seus resultados.</p>
                      </div>
                      <button type="button" className="affiliate-primary" onClick={() => openTab('links')}>
                        <Link2 size={16} aria-hidden="true" />
                        Criar meu primeiro link
                      </button>
                    </div>

                    <div className="affiliate-school-toolbar">
                      <div>
                        <h3>Trilhas de aprendizagem</h3>
                        <p className="affiliate-card-subtitle">Guias práticos para cada etapa da sua divulgação.</p>
                      </div>
                      <label className="affiliate-school-search">
                        <span className="affiliate-visually-hidden">Buscar trilhas e aulas</span>
                        <Search size={17} aria-hidden="true" />
                        <input
                          type="search"
                          value={schoolSearch}
                          onChange={(event) => setSchoolSearch(event.target.value)}
                          placeholder="Buscar conteúdo"
                        />
                      </label>
                    </div>

                    <div className="affiliate-school-grid">
                      {schoolTracks
                        .filter((track) => `${track.category} ${track.title} ${track.description} ${track.lessons.map((lesson) => lesson.title).join(' ')}`.toLocaleLowerCase('pt-BR').includes(schoolSearch.trim().toLocaleLowerCase('pt-BR')))
                        .map((track, index) => {
                          const isOpen = openSchoolTrack === track.id;
                          const isTemplate = track.format === 'templates';
                          return (
                            <article className={`affiliate-school-track${isOpen ? ' is-open' : ''}`} key={track.id}>
                              <div className={`affiliate-school-track-art is-variant-${index + 1}`}>
                                {index === 0 ? <Link2 size={25} aria-hidden="true" /> : index === 1 ? <CircleHelp size={25} aria-hidden="true" /> : <ChartNoAxesCombined size={25} aria-hidden="true" />}
                                <span>{track.category}</span>
                              </div>
                              <div className="affiliate-school-track-content">
                                <p className="affiliate-school-track-meta">
                                  <BookOpen size={14} aria-hidden="true" /> {track.lessons.length} {isTemplate ? 'modelos' : 'aulas'}
                                </p>
                                <h4>{track.title}</h4>
                                <p className="affiliate-school-track-description">{track.description}</p>
                                <button
                                  className="affiliate-text-button affiliate-school-toggle"
                                  type="button"
                                  aria-expanded={isOpen}
                                  aria-controls={`school-track-${track.id}`}
                                  onClick={() => setOpenSchoolTrack(isOpen ? null : track.id)}
                                >
                                  {isOpen ? 'Fechar' : isTemplate ? 'Ver modelos' : 'Ver aulas'}
                                  <ChevronDown size={16} aria-hidden="true" className={isOpen ? 'is-open' : ''} />
                                </button>
                                {isOpen && (
                                  <ol className="affiliate-school-lessons" id={`school-track-${track.id}`}>
                                    {track.lessons.map((lesson, lessonIndex) => (
                                      <li key={lesson.title}>
                                        <span className="affiliate-school-lesson-number">{lessonIndex + 1}</span>
                                        <div><h5>{lesson.title}</h5><p>{lesson.body}</p></div>
                                      </li>
                                    ))}
                                  </ol>
                                )}
                              </div>
                            </article>
                          );
                        })}
                    </div>
                    {schoolTracks.every((track) => !`${track.category} ${track.title} ${track.description} ${track.lessons.map((lesson) => lesson.title).join(' ')}`.toLocaleLowerCase('pt-BR').includes(schoolSearch.trim().toLocaleLowerCase('pt-BR'))) && (
                      <div className="affiliate-card affiliate-school-empty">
                        <Search size={22} aria-hidden="true" />
                        <p>Nenhum conteúdo encontrado para “{schoolSearch}”.</p>
                        <button type="button" className="affiliate-text-button" onClick={() => setSchoolSearch('')}>Limpar busca</button>
                      </div>
                    )}
                    <p className="affiliate-school-footnote">O conteúdo é informativo. Preços e disponibilidade são confirmados na página de cada hospedagem.</p>
                  </section>
                )}

                {activeTab === 'profile' && (
                  <section className="affiliate-profile-layout">
                    <div className="affiliate-card affiliate-profile-card">
                      <div className="affiliate-card-head">
                        <div>
                          <h3>Dados do perfil</h3>
                          <p className="affiliate-card-subtitle">
                            Informações usadas para identificar sua conta no programa.
                          </p>
                        </div>
                      </div>
                      <dl className="affiliate-profile-details">
                        <div>
                          <dt>Tipo de perfil</dt>
                          <dd>Afiliado</dd>
                        </div>
                        <div>
                          <dt>Nickname de divulgação</dt>
                          <dd>{nickname ? `@${nickname}` : 'Ainda não definido'}</dd>
                        </div>
                        <div>
                          <dt>E-mail da conta</dt>
                          <dd>
                            {session?.user.email ||
                              (localPreview
                                ? 'Demonstração local, sem e-mail real'
                                : 'Não disponível')}
                          </dd>
                        </div>
                      </dl>
                    </div>
                    <div className="affiliate-card affiliate-profile-card">
                      <div className="affiliate-card-head">
                        <div>
                          <h3>Segurança da conta</h3>
                          <p className="affiliate-card-subtitle">
                            Envie um link seguro para escolher uma nova senha.
                          </p>
                        </div>
                      </div>
                      <button
                        className="affiliate-secondary"
                        type="button"
                        disabled={!session?.user.email || authBusy || localPreview}
                        onClick={() => void sendProfilePasswordReset()}
                      >
                        <KeyRound size={16} aria-hidden="true" />
                        {authBusy ? 'Enviando link…' : 'Enviar link para alterar senha'}
                      </button>
                      {localPreview && (
                        <p className="affiliate-profile-note">
                          Esta ação fica disponível quando você entrar com uma conta real.
                        </p>
                      )}
                    </div>
                  </section>
                )}

                {activeTab === 'commissions' && (
                  <section className="affiliate-card">
                    <div className="affiliate-card-head">
                      <div>
                        <h3>Suas reservas indicadas</h3>
                        <p className="affiliate-card-subtitle">
                          Acompanhe o andamento das indicações. Dados do hóspede permanecem
                          privados.
                        </p>
                      </div>
                    </div>
                    <div className="affiliate-filters" aria-label="Filtros de indicações">
                      <label className="affiliate-filter-field">
                        <span>Imóvel</span>
                        <select
                          value={conversionFilters.listingId}
                          onChange={(event) => {
                            setConversionPage(1);
                            setConversionFilters((current) => ({
                              ...current,
                              listingId: event.target.value,
                            }));
                          }}
                        >
                          <option value="">Todos os imóveis</option>
                          {properties.map((property) => (
                            <option key={property.id} value={property.id}>
                              {property.title || property.name || `Imóvel ${property.id}`}
                            </option>
                          ))}
                        </select>
                      </label>
                      <label className="affiliate-filter-field">
                        <span>Status da comissão</span>
                        <select
                          value={conversionFilters.commissionStatus}
                          onChange={(event) => {
                            setConversionPage(1);
                            setConversionFilters((current) => ({
                              ...current,
                              commissionStatus: event.target.value,
                            }));
                          }}
                        >
                          <option value="">Todos os status</option>
                          <option value="pending">Pendente</option>
                          <option value="review">Em análise</option>
                          <option value="approved">Aprovada</option>
                          <option value="paid">Paga</option>
                          <option value="cancelled">Cancelada</option>
                        </select>
                      </label>
                      <label className="affiliate-filter-field">
                        <span>Entrada a partir de</span>
                        <input
                          type="date"
                          value={conversionFilters.from}
                          max={conversionFilters.to || undefined}
                          onChange={(event) => {
                            setConversionPage(1);
                            setConversionFilters((current) => ({
                              ...current,
                              from: event.target.value,
                            }));
                          }}
                        />
                      </label>
                      <label className="affiliate-filter-field">
                        <span>Entrada até</span>
                        <input
                          type="date"
                          value={conversionFilters.to}
                          min={conversionFilters.from || undefined}
                          onChange={(event) => {
                            setConversionPage(1);
                            setConversionFilters((current) => ({
                              ...current,
                              to: event.target.value,
                            }));
                          }}
                        />
                      </label>
                      {hasConversionFilters && (
                        <button
                          className="affiliate-filter-clear"
                          type="button"
                          onClick={() => {
                            setConversionPage(1);
                            setConversionFilters({
                              listingId: '',
                              commissionStatus: '',
                              from: '',
                              to: '',
                            });
                          }}
                        >
                          Limpar filtros
                        </button>
                      )}
                    </div>
                    <p className="affiliate-filter-hint">
                      O período considera a data de entrada da estadia.
                    </p>
                    <div className="affiliate-commission-legend">
                      <span>
                        <i className="status-dot is-pending" />
                        Em análise
                      </span>
                      <span>
                        <i className="status-dot is-approved" />
                        Aprovada
                      </span>
                      <span>
                        <i className="status-dot is-paid" />
                        Paga
                      </span>
                    </div>
                    {displayedConversions.map((item, index) => (
                      <ConversionRow key={`${item.listing_id}-${index}`} item={item} />
                    ))}
                    {displayedConversions.length === 0 && (
                      <p className="affiliate-empty">
                        {hasConversionFilters
                          ? 'Nenhuma indicação corresponde aos filtros selecionados.'
                          : 'Nenhuma reserva atribuída ainda. Quando houver, ela aparecerá nesta lista.'}
                      </p>
                    )}
                    <AffiliatePagination
                      page={conversionPage}
                      hasMore={conversionMore}
                      onChange={setConversionPage}
                      label="Páginas de reservas e comissões"
                    />
                  </section>
                )}

                {activeTab === 'finance' && (
                  <section className="affiliate-finance-layout">
                    <div className="affiliate-card affiliate-start">
                      <div>
                        <h2>Comissões aprovadas</h2>
                        <p><strong>{formatCurrency(dashboardApprovedCents, 'BRL')}</strong> no acumulado</p>
                      </div>
                      <button className="affiliate-secondary" type="button" onClick={() => openTab('commissions')}>
                        Ver comissões por reserva
                      </button>
                    </div>
                    {localPreview ? (
                      <>
                        <div className="affiliate-wallet-card">
                          <span>Saldo disponível demonstrativo</span>
                          <strong>R$ 286,00</strong>
                          <p>
                            Valores fictícios para visualização. Saques ainda não estão conectados a
                            esta prévia.
                          </p>
                          <button className="affiliate-primary" type="button" disabled>
                            Solicitar saque <ArrowUpRight size={15} aria-hidden="true" />
                          </button>
                        </div>
                        <div className="affiliate-finance-details">
                          <article>
                            <Wallet size={19} aria-hidden="true" />
                            <span>Em processamento</span>
                            <strong>R$ 200,00</strong>
                          </article>
                          <article>
                            <BadgeDollarSign size={19} aria-hidden="true" />
                            <span>Taxa por solicitação</span>
                            <strong>R$ 5,00</strong>
                          </article>
                          <article>
                            <ClipboardList size={19} aria-hidden="true" />
                            <span>Saque mínimo</span>
                            <strong>R$ 150,00</strong>
                          </article>
                        </div>
                        <div className="affiliate-finance-notice">
                          <CircleHelp size={19} aria-hidden="true" />
                          <div>
                            <strong>Como funcionam os repasses</strong>
                            <p>
                              O pedido mínimo é de R$ 150. Cada solicitação tem taxa de R$ 5 e os
                              repasses são processados a cada 15 dias, após cadastro e validação dos
                              dados financeiros.
                            </p>
                          </div>
                        </div>
                      </>
                    ) : (
                      <div className="affiliate-state-card affiliate-finance-unavailable">
                        <span className="affiliate-state-icon">
                          <Wallet size={21} aria-hidden="true" />
                        </span>
                        <h3>Dados financeiros em preparação</h3>
                        <p>
                          Esta área mostrará seu saldo, extrato e solicitações de saque quando a
                          integração financeira estiver disponível.
                        </p>
                        <p>
                          Regras previstas: saque mínimo de R$ 150, taxa de R$ 5 por solicitação e
                          processamento quinzenal.
                        </p>
                      </div>
                    )}
                  </section>
                )}

                {activeTab === 'admin' && canManageAffiliateAdmin && session && (
                  <AffiliateAdminPanel />
                )}
              </div>
            </div>
          </>
        )}
        {canManageAffiliateAdmin && status !== 'approved' && session && !localPreview && (
          <section className="affiliate-admin-entry">
            <div>
              <p className="affiliate-kicker">Área interna</p>
              <h2>Administração de afiliados</h2>
              <p>Gerencie solicitações, imóveis liberados e revisões de comissão.</p>
            </div>
            <AffiliateAdminPanel />
          </section>
        )}
      </div>
    </main>
  );
}
