<article id="home-initial-highlight" class="home-initial-highlight" data-property-id="{{ $propertyId }}" aria-labelledby="home-initial-highlight-title">
    <a href="{{ $canonicalUrl }}" aria-label="Conheça {{ $title }}">
        <picture>
            @if (isset($imageSources['srcSet']))
                <source media="(min-width: 768px)" srcset="{{ $imageSources['srcSet'] }}" sizes="{{ $imageSources['sizes'] }}">
            @endif
            <img class="home-initial-highlight__image" src="{{ $imageSources['src'] }}" @isset($imageSources['srcSet']) srcset="{{ $imageSources['srcSet'] }}" sizes="{{ $imageSources['sizes'] }}" @endisset @isset($imageSources['width']) width="{{ $imageSources['width'] }}" height="{{ $imageSources['height'] }}" @endisset alt="{{ $title }}" loading="eager" fetchpriority="high" decoding="async">
        </picture>
        <span class="home-initial-highlight__content">
            <span>Uma hospedagem para começar bem</span>
            <strong id="home-initial-highlight-title">{{ $title }}</strong>
            <span>Ver acomodação <span aria-hidden="true">↗</span></span>
        </span>
    </a>
</article>
