<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Pdv extends Model
{
    protected $table = 'pdvs';

    protected $primaryKey = 'numero';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['numero', 'responsable', 'telephone', 'notes', 'actif'];

    protected function casts(): array
    {
        return ['actif' => 'boolean'];
    }
}
