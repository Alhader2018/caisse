@if ($paginator->hasPages())
    <nav class="pager no-print" aria-label="Pagination">
        <span>Page {{ $paginator->currentPage() }}@if (method_exists($paginator, 'lastPage')) sur {{ $paginator->lastPage() }}@endif</span>
        <span style="display:flex;gap:8px">
            @if ($paginator->onFirstPage())
                <span class="btn btn-sm" aria-disabled="true">← Précédent</span>
            @else
                <a class="btn btn-sm" href="{{ $paginator->previousPageUrl() }}" rel="prev">← Précédent</a>
            @endif
            @if ($paginator->hasMorePages())
                <a class="btn btn-sm" href="{{ $paginator->nextPageUrl() }}" rel="next">Suivant →</a>
            @else
                <span class="btn btn-sm" aria-disabled="true">Suivant →</span>
            @endif
        </span>
    </nav>
@endif
