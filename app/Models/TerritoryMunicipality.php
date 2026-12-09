<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TerritoryMunicipality extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'valid_from' => 'date:Y-m-d', 'valid_to' => 'date:Y-m-d'];
    }
}
