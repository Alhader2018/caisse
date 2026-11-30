<?php

namespace App\Models;

use App\Support\Caisse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Commercial extends Model
{
    protected $table = 'commerciaux';

    protected $fillable = ['nom', 'numero', 'telephone', 'actif'];

    protected function casts(): array
    {
        return ['actif' => 'boolean'];
    }

    /** PDV du portefeuille de ce commercial */
    public function pdvs(): HasMany
    {
        return $this->hasMany(Pdv::class, 'commercial_id')->orderBy('numero');
    }

    public function label(): string
    {
        return $this->nom . ($this->numero ? ' · ' . Caisse::formatPdv($this->numero) : '');
    }
}
