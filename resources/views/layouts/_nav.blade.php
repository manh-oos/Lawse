<header class="lawse-nav">
    <div class="lawse-container lawse-nav__inner">
        <a href="{{ route('chat.show') }}" class="lawse-nav__brand">
            <span class="lawse-nav__mark" aria-hidden="true"></span>
            Lawse
        </a>

        <nav class="lawse-nav__links" aria-label="Primary">
            <a href="{{ route('chat.show') }}" class="lawse-nav__link {{ request()->routeIs('chat.*') ? 'is-active' : '' }}">Ask the assistant</a>
            <a href="{{ route('sources.index') }}" class="lawse-nav__link {{ request()->routeIs('sources.*') ? 'is-active' : '' }}">Sources</a>
        </nav>
    </div>
</header>
