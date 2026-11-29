<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Reclamation extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'journee'           => 'date:Y-m-d',
            'montant_declare'   => 'integer',
            'montant_operateur' => 'integer',
            'ecart'             => 'integer',
            'resolved_at'       => 'datetime',
        ];
    }

    public function teteDePont(): BelongsTo
    {
        return $this->belongsTo(TeteDePont::class);
    }

    public function operation(): BelongsTo
    {
        return $this->belongsTo(Operation::class)->withTrashed();
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function isActive(): bool
    {
        return in_array($this->statut, ['ouverte', 'en_cours'], true);
    }
}
