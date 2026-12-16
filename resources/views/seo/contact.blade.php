@extends('seo.discovery-layout')
@section('discovery-content')
<section class="guide-hero"><div class="guide-shell">
    <nav class="guide-breadcrumb" aria-label="Caminho da página"><a href="/">Início</a><span>/</span><span>Contato</span></nav>
    <p class="guide-eyebrow">CENTRAL DE RESERVAS CALDAS NOVAS</p>
    <h1>Fale com a nossa equipe</h1>
    <p class="guide-lead">Tire dúvidas sobre hospedagens, condições e reservas pelos nossos canais de atendimento.</p>
</div></section>
<section class="guide-shell discovery-section" aria-label="Canais de atendimento">
    <div class="guide-cta">
        <div><h2>Atendimento por e-mail</h2><p>Escreva para a equipe da Central de Reservas Caldas Novas.</p></div>
        <a class="public-action" href="mailto:{{ $email }}">{{ $email }}</a>
    </div>
    @if ($whatsapp !== null)
        <div class="guide-cta">
            <div><h2>Atendimento pelo WhatsApp</h2><p>Converse com a equipe sobre sua hospedagem.</p></div>
            <a class="public-action" href="https://wa.me/{{ $whatsapp }}">Abrir WhatsApp</a>
        </div>
    @endif
    <div class="contact-form-panel">
        <h2>Envie uma mensagem</h2>
        @if (session('contact_sent'))
            <p role="status">Sua mensagem foi encaminhada para a equipe.</p>
        @endif
        @if ($errors->any())
            <div role="alert"><p>Confira os campos informados.</p><ul>
                @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
            </ul></div>
        @endif
        <form method="POST" action="{{ route('contact.store', absolute: false) }}" class="contact-form">
            @csrf
            <label for="contact-name">Nome</label>
            <input id="contact-name" name="name" value="{{ is_string(old('name')) ? old('name') : '' }}" autocomplete="name" maxlength="120" required>
            <label for="contact-email">E-mail</label>
            <input id="contact-email" name="email" type="email" value="{{ is_string(old('email')) ? old('email') : '' }}" autocomplete="email" maxlength="254" required>
            <label for="contact-phone">Telefone (opcional)</label>
            <input id="contact-phone" name="phone" type="tel" value="{{ is_string(old('phone')) ? old('phone') : '' }}" autocomplete="tel" maxlength="30">
            <label for="contact-subject">Assunto</label>
            <select id="contact-subject" name="subject" required>
                <option value="">Selecione</option>
                @foreach ($subjects as $subject)
                    <option value="{{ $subject }}" @selected(old('subject') === $subject)>{{ $subject }}</option>
                @endforeach
            </select>
            <label for="contact-message">Mensagem</label>
            <textarea id="contact-message" name="message" minlength="10" maxlength="3000" rows="6" required>{{ is_string(old('message')) ? old('message') : '' }}</textarea>
            <button type="submit" class="public-action">Enviar mensagem</button>
        </form>
    </div>
    <p><a href="/">Voltar à busca de reservas</a> · <a href="/pt/apartments/0">Consultar hospedagens</a></p>
</section>
@endsection
