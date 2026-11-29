<?php

namespace App\Models;

use App\Support\Caisse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Operation extends Model
{
    use SoftDeletes;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'journee'      => 'date:Y-m-d',
            'montant'      => 'integer',
            'validated_at' => 'datetime',
        ];
    }

    public function teteDePont(): BelongsTo
    {
        return $this->belongsTo(TeteDePont::class);
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(SessionCaisse::class, 'session_caisse_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function validatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by');
    }

    public function pdv(): BelongsTo
    {
        return $this->belongsTo(Pdv::class, 'pdv_numero', 'numero');
    }

    /** @return array{0:int,1:int,2:int} */
    public function deltas(): array
    {
        return Caisse::deltas($this->type_op, $this->reglement, (int) $this->montant);
    }

    public function shortLabel(): string
    {
        return Caisse::shortLabel($this->type_op);
    }

    public function fullLabel(): string
    {
        return Caisse::fullLabel($this->type_op, $this->reglement);
    }

    public function reglementLabel(): string
    {
        return Caisse::reglementLabel($this->type_op, $this->reglement);
    }

    public function target(): string
    {
        return $this->pdv_numero ? Caisse::formatPdv($this->pdv_numero) : ($this->compte_libelle ?: '—');
    }

    public function journeeIso(): string
    {
        return $this->journee->format('Y-m-d');
    }
}
