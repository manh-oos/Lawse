@if ($paginator->hasPages())
    <nav class="lawse-pagination" role="navigation" aria-label="Pagination">
        @if ($paginator->onFirstPage())
            <span class="lawse-pagination__link lawse-pagination__link--disabled">&laquo; Previous</span>
        @else
            <a class="lawse-pagination__link" href="{{ $paginator->previousPageUrl() }}" rel="prev">&laquo; Previous</a>
        @endif

        <span class="lawse-pagination__label">
            Page {{ $paginator->currentPage() }} of {{ $paginator->lastPage() }}
        </span>

        @if ($paginator->onLastPage())
            <span class="lawse-pagination__link lawse-pagination__link--disabled">Next &raquo;</span>
        @else
            <a class="lawse-pagination__link" href="{{ $paginator->nextPageUrl() }}" rel="next">Next &raquo;</a>
        @endif
    </nav>
@endif
