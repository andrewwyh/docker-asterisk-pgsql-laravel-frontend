<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SipTrunk extends Model
{
    protected $connection = 'sqlite';

    protected $guarded = ['id'];

    protected $hidden = ['password'];

    protected $casts = ['password' => 'encrypted', 'enabled' => 'boolean', 'checked_at' => 'datetime'];

    public function pbxId(): string
    {
        return $this->mode === 'peer' ? $this->username : 'sipgw-'.$this->id;
    }

    public static function accessible(Tenant $tenant)
    {
        return self::where(function ($query) use ($tenant) {
            $query->where('tenant_id', $tenant->id)->orWhereIn('id',
                $tenant->getConnection()->table('sip_grants')->where('tenant_id', $tenant->id)->select('trunk_id'));
        });
    }
}
