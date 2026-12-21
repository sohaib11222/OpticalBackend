<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OperatorWorkstation extends Model
{
    protected $guarded = [];

    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'approver_membership_version' => 'integer',
            'approver_auth_version' => 'integer',
            'generation' => 'integer',
        ];
    }

    public function approver()
    {
        return $this->belongsTo(ShopMembership::class, 'approver_membership_id');
    }
}

