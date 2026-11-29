@if (session('success'))
    <div class="alert alert-success no-print" role="status">{{ session('success') }}</div>
@endif
@if (session('warning'))
    <div class="alert alert-warning no-print" role="status">{{ session('warning') }}</div>
@endif
@if (session('error'))
    <div class="alert alert-error no-print" role="alert"><strong>Action refusée</strong>{{ session('error') }}</div>
@endif
@if ($errors->any())
    <div class="alert alert-error no-print" role="alert">
        <strong>Vérifiez la saisie</strong>
        <ul>@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
    </div>
@endif
