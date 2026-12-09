import {
  ArrowDown,
  ArrowRight,
  BriefcaseBusiness,
  Camera,
  ChartNoAxesCombined,
  ChevronDown,
  GraduationCap,
  Link2,
  Megaphone,
  MessageCircle,
  TicketPercent,
  UserRoundPlus,
} from 'lucide-react';
import { LogoCRCN } from '../LogoCRCN';
import './affiliate-program.css';

const portal = '/afiliados/entrar';
const signup = '/afiliados/cadastro';

const steps = [
  {
    icon: UserRoundPlus,
    title: 'Preencha seu cadastro',
    description:
      'Crie sua conta e confirme o e-mail. Depois, preencha seus dados ou os da sua empresa e envie para a Central conferir.',
  },
  {
    icon: Link2,
    title: 'Crie e compartilhe seu link',
    description:
      'Quando a Central aprovar seu cadastro, escolha uma hospedagem e mande seu link pelo WhatsApp, Instagram ou onde você já conversa com seu público.',
  },
  {
    icon: ChartNoAxesCombined,
    title: 'Veja suas reservas e comissões',
    description:
      'No portal, você vê quantos cliques seus links receberam, quais reservas foram feitas por eles e quanto você pode ganhar.',
  },
];

const benefits = [
  {
    icon: GraduationCap,
    title: 'Treinamento na Escola do Afiliado',
    description:
      'Aprenda a escolher uma hospedagem, criar seu primeiro link e entender suas comissões. As aulas ficam no portal.',
  },
  {
    icon: Megaphone,
    title: 'Material pronto para divulgar',
    description:
      'Use os modelos de mensagem do portal. Adapte o texto do seu jeito, coloque seu link e compartilhe no WhatsApp ou nas redes sociais.',
  },
  {
    icon: TicketPercent,
    title: 'Cupons de desconto personalizados',
    description:
      'Estamos preparando cupons que você poderá compartilhar com seu público nas campanhas participantes.',
  },
];

const audiences = [
  {
    icon: Camera,
    title: 'Quem cria conteúdo',
    description: 'Coloque seu link em vídeos, posts ou roteiros sobre Caldas Novas.',
  },
  {
    icon: BriefcaseBusiness,
    title: 'Quem trabalha com turismo',
    description: 'Indique lugares para ficar a quem está planejando uma viagem.',
  },
  {
    icon: MessageCircle,
    title: 'Quem dá dicas de viagem',
    description: 'Mande seu link quando amigos ou pessoas dos seus grupos pedirem uma indicação.',
  },
];

const questions = [
  {
    question: 'Posso começar mesmo sem ter experiência?',
    answer:
      'Sim. A Escola do Afiliado mostra como criar seu primeiro link. Os modelos de mensagem ajudam você a fazer a primeira divulgação.',
  },
  {
    question: 'Já tenho conta na Central. Preciso criar outra?',
    answer:
      'Use o mesmo e-mail e a mesma senha para entrar no portal. Lá você pode preencher seu cadastro de afiliado.',
  },
  {
    question: 'Quando posso criar meu link?',
    answer:
      'Você já pode preencher seu cadastro depois de confirmar o e-mail. A criação de links fica disponível assim que a Central aprovar o cadastro.',
  },
  {
    question: 'Quais hospedagens posso indicar?',
    answer:
      'Você pode indicar as hospedagens que aparecem no portal. A lista tem opções da Central e de parceiros.',
  },
  {
    question: 'Já posso criar meu cupom de desconto?',
    answer:
      'Os cupons personalizados ainda estão em preparação. Você já pode criar e compartilhar seu link quando a Central aprovar seu cadastro.',
  },
  {
    question: 'O que acontece se a reserva for cancelada?',
    answer:
      'Se a reserva for cancelada, a comissão também é cancelada. Você pode conferir isso no portal.',
  },
  {
    question: 'Quem recebe o pagamento da reserva?',
    answer:
      'A Central recebe o pagamento. A pessoa que vai viajar escolhe as datas, faz a reserva e paga pelo site da Central.',
  },
  {
    question: 'Onde vejo minhas comissões?',
    answer:
      'Entre no portal e abra a aba Comissões. Lá você vê quanto pode ganhar e se a comissão está em análise, aprovada ou paga.',
  },
];

export function AffiliateProgramPage() {
  return (
    <div className="affiliate-program">
      <header className="affiliate-program-header">
        <div className="affiliate-program-container">
          <a
            className="affiliate-program-brand"
            href="/"
            aria-label="Central de Reservas Caldas Novas"
          >
            <LogoCRCN size="sm" />
          </a>
          <nav className="affiliate-program-nav" aria-label="Navegação do programa">
            <a href="#como-funciona">Como funciona</a>
            <a href="#beneficios">Benefícios</a>
            <a href="#comissoes">Comissões</a>
            <a href="#duvidas">Dúvidas</a>
          </nav>
          <a href={portal} className="affiliate-program-enter">
            Entrar no portal <ArrowRight size={16} aria-hidden="true" />
          </a>
        </div>
      </header>

      <main>
        <section className="affiliate-program-hero" aria-labelledby="affiliate-program-title">
          <div className="affiliate-program-container affiliate-program-hero-grid">
            <div className="affiliate-program-hero-content">
              <p className="affiliate-program-kicker">Programa de afiliados</p>
              <h1 id="affiliate-program-title">
                Indique hospedagens.
                <br />
                <em>Ganhe uma renda extra.</em>
              </h1>
              <p className="affiliate-program-intro">
                Já pedem suas dicas de Caldas Novas? Mande seu link da Central. A pessoa reserva e
                paga pelo site, e você pode ganhar comissão pela indicação.
              </p>
              <div className="affiliate-program-actions">
                <a href={signup} className="affiliate-program-cta">
                  Quero ser afiliado <ArrowRight size={19} aria-hidden="true" />
                </a>
                <a href="#como-funciona" className="affiliate-program-text-link">
                  Como funciona <ArrowDown size={17} aria-hidden="true" />
                </a>
              </div>
            </div>
            <div className="affiliate-program-earnings">
              <p className="affiliate-program-earnings-lead">Você pode receber de</p>
              <p className="affiliate-program-earnings-rate">30% a 40%</p>
              <p className="affiliate-program-earnings-basis">
                da comissão que a Central ganha pela reserva feita pelo seu link.
              </p>
              <a href="#comissoes" className="affiliate-program-earnings-link">
                Veja quanto você pode ganhar <ArrowDown size={17} aria-hidden="true" />
              </a>
            </div>
          </div>
        </section>

        <section
          id="beneficios"
          className="affiliate-program-section affiliate-program-container"
          aria-labelledby="affiliate-program-benefits"
        >
          <div className="affiliate-program-section-intro">
            <h2 id="affiliate-program-benefits">O que você recebe para começar</h2>
            <p>Aprenda a fazer sua primeira indicação e use os materiais para divulgar.</p>
          </div>
          <ul className="affiliate-program-feature-list">
            {benefits.map(({ icon: Icon, title, description }) => (
              <li key={title}>
                <Icon size={25} aria-hidden="true" />
                <h3>{title}</h3>
                <p>{description}</p>
              </li>
            ))}
          </ul>
        </section>

        <section
          id="como-funciona"
          className="affiliate-program-section affiliate-program-container affiliate-program-split"
          aria-labelledby="affiliate-program-steps"
        >
          <div className="affiliate-program-section-intro">
            <h2 id="affiliate-program-steps">Fácil de indicar. Fácil de reservar.</h2>
            <p>
              Você compartilha um link. Por ele, quem vai viajar vê as fotos, escolhe as datas,
              confere o preço e paga a reserva no site da Central.
            </p>
          </div>
          <ol className="affiliate-program-steps">
            {steps.map(({ icon: Icon, title, description }) => (
              <li key={title}>
                <span className="affiliate-program-step-icon">
                  <Icon size={22} aria-hidden="true" />
                </span>
                <div>
                  <h3>{title}</h3>
                  <p>{description}</p>
                </div>
              </li>
            ))}
          </ol>
        </section>

        <section
          id="comissoes"
          className="affiliate-program-section affiliate-program-commission"
          aria-labelledby="affiliate-program-commission-title"
        >
          <div className="affiliate-program-container">
            <div className="affiliate-program-split">
              <div className="affiliate-program-section-intro">
                <h2 id="affiliate-program-commission-title">Quanto posso ganhar no mês?</h2>
                <p>
                  Veja dois exemplos com uma média de <strong>R$ 100 de comissão</strong> por
                  reserva aprovada.
                </p>
              </div>
              <div className="affiliate-program-simulation">
                <p className="affiliate-program-simulation-label">Simulação de renda extra</p>
                <dl>
                  <div>
                    <dt>30 reservas aprovadas no mês</dt>
                    <dd>R$ 3 mil</dd>
                  </div>
                  <div>
                    <dt>50 reservas aprovadas no mês</dt>
                    <dd>R$ 5 mil</dd>
                  </div>
                </dl>
                <p>
                  Seus ganhos variam conforme a quantidade de reservas aprovadas e o valor de cada
                  comissão.
                </p>
              </div>
            </div>
            <div className="affiliate-program-split affiliate-program-commission-rules">
              <h3>Quando eu ganho comissão?</h3>
              <div className="affiliate-program-section-intro">
                <p>
                  A reserva precisa ser feita pelo seu link e seguir as regras do programa. A
                  Central confere se a reserva foi paga e se a estadia terminou antes de aprovar a
                  comissão.
                </p>
                <p>Se a reserva for cancelada, a comissão também é cancelada.</p>
              </div>
            </div>
          </div>
        </section>

        <section
          className="affiliate-program-section affiliate-program-container"
          aria-labelledby="affiliate-program-audiences"
        >
          <h2 id="affiliate-program-audiences">Quem pode ser afiliado?</h2>
          <ul className="affiliate-program-feature-list">
            {audiences.map(({ icon: Icon, title, description }) => (
              <li key={title}>
                <Icon size={25} aria-hidden="true" />
                <h3>{title}</h3>
                <p>{description}</p>
              </li>
            ))}
          </ul>
        </section>

        <section
          id="duvidas"
          className="affiliate-program-section affiliate-program-faq"
          aria-labelledby="affiliate-program-questions"
        >
          <div className="affiliate-program-container affiliate-program-split">
            <h2 id="affiliate-program-questions">Perguntas frequentes</h2>
            <div>
              {questions.map(({ question, answer }) => (
                <details key={question}>
                  <summary>
                    {question}
                    <ChevronDown size={19} aria-hidden="true" />
                  </summary>
                  <p>{answer}</p>
                </details>
              ))}
            </div>
          </div>
        </section>

        <section
          className="affiliate-program-container affiliate-program-bottom"
          aria-labelledby="affiliate-program-start"
        >
          <div>
            <h2 id="affiliate-program-start">Comece pela sua primeira indicação</h2>
            <p>
              Faça seu cadastro. Assim que ele for aprovado, você pode criar seu link e começar a
              divulgar.
            </p>
          </div>
          <a href={signup} className="affiliate-program-cta">
            Quero ser afiliado <ArrowRight size={19} aria-hidden="true" />
          </a>
        </section>
      </main>
    </div>
  );
}
