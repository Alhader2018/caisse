<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Pdv extends Model
{
    protected $table = 'pdvs';

    protected $primaryKey = 'numero';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['numero', 'responsable', 'telephone', 'type', 'commercial_id', 'notes', 'actif'];

    protected function casts(): array
    {
        return ['actif' => 'boolean'];
    }

    public function commercial(): BelongsTo
    {
        return $this->belongsTo(Commercial::class, 'commercial_id');
    }
}
