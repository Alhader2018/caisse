@php($meta = \App\Support\Caisse::OP_STATUTS[$op->statut] ?? ['label' => $op->statut, 'badge' => 'muted'])
<span class="badge badge-{{ $meta['badge'] }}">{{ $meta['label'] }}</span>
