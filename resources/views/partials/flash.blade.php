{{-- Les succès s'affichent en « toast » (voir layouts/app). Avertissements et erreurs restent visibles. --}}
@if (session('warning'))
    <div class="flash flash-warning no-print" role="status">{{ session('warning') }}</div>
@endif
@if (session('error'))
    <div class="flash flash-error no-print" role="alert"><div><strong>Action refusée</strong>{{ session('error') }}</div></div>
@endif
@if ($errors->any())
    <div class="flash flash-error no-print" role="alert">
        <div><strong>Vérifiez la saisie</strong><ul>@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>
    </div>
@endif
