@extends('seo.discovery-layout')
@section('discovery-content')
<section class="guide-hero"><div class="guide-shell">
    <nav class="guide-breadcrumb" aria-label="Caminho da página"><a href="/">Início</a><span>/</span><span>Hospedagens</span></nav>
    <p class="guide-eyebrow">CENTRAL DE RESERVAS CALDAS NOVAS</p>
    <h1>Aluguel de temporada em Caldas Novas</h1>
    <p class="guide-lead">Compare as acomodações e consulte as condições de cada apartamento para suas datas.</p>
</div></section>
<section class="guide-shell discovery-section" aria-label="Apartamentos">
    <div class="discovery-grid">
    @foreach ($listings as $listing)
        <article class="discovery-card">
            <a href="{{ $catalog->listingPath($listing) }}">
                @if (!empty($listing['images'][0]))
                    <img src="{{ $listing['images'][0] }}" alt="" width="720" height="450" loading="{{ $loop->first ? 'eager' : 'lazy' }}" decoding="async">
                @endif
                <div>
                    <p class="guide-eyebrow">{{ $listing['city'] }}</p>
                    <h2>{{ $listing['name'] }}</h2>
                    <p>{{ $listing['maxGuests'] }} hóspedes · {{ $listing['bedrooms'] ?? 'Consulte' }} quartos</p>
                    <strong>Ver apartamento ↗</strong>
                </div>
            </a>
        </article>
    @endforeach
    </div>
    <nav class="guide-breadcrumb" aria-label="Páginas de hospedagens">
        @if ($page > 0)<a rel="prev" href="/pt/apartments/{{ $page - 1 }}">Anterior</a>@endif
        <span>Página {{ $page + 1 }} de {{ $pageCount }}</span>
        @if ($page + 1 < $pageCount)<a rel="next" href="/pt/apartments/{{ $page + 1 }}">Próxima</a>@endif
    </nav>
</section>
@endsection
