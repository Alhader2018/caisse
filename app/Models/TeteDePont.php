<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TeteDePont extends Model
{
    protected $table = 'tetes_de_pont';

    protected $fillable = ['code', 'nom', 'numero', 'sheet_name', 'actif'];

    protected function casts(): array
    {
        return ['actif' => 'boolean'];
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(SessionCaisse::class);
    }

    public function label(): string
    {
        return "{$this->nom} ({$this->code})";
    }
}
