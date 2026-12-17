<?php

namespace App\Services;

use App\Models\Tenant;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class TenantInventory
{
    public const COLUMNS = [
        'endpoints' => ['id', 'context', 'transport', 'auth', 'aors', 'allow', 'callerid'],
        'auths' => ['id', 'auth_type', 'username', 'realm'],
        'aors' => ['id', 'max_contacts', 'default_expiration', 'maximum_expiration', 'qualify_frequency'],
    ];

    public function paginate(Tenant $tenant, string $resource, bool $showPasswords = false): LengthAwarePaginator
    {
        $query = $this->query($tenant, $resource, $showPasswords ? 'asterisk_write' : 'asterisk');
        if ($resource === 'endpoints') {
            $query->selectRaw(<<<'SQL'
                CASE WHEN EXISTS (
                    SELECT 1 FROM ps_contacts AS c
                    WHERE c.endpoint = ps_endpoints.id
                      AND c.expiration_time > EXTRACT(EPOCH FROM CURRENT_TIMESTAMP)
                ) THEN 'yes' ELSE 'no' END AS registered
                SQL);
        }

        if ($showPasswords) {
            $query->addSelect('password');
        }

        return $query->orderBy('id')->paginate(25)->withQueryString();
    }

    public function query(Tenant $tenant, string $resource, string $connection = 'asterisk'): Builder
    {
        $table = 'ps_'.$resource;
        $query = DB::connection($connection)->table($table)->select(self::COLUMNS[$resource]);

        if ($resource === 'endpoints') {
            $query->where('context', $tenant->context);
        } else {
            $fields = $resource === 'auths' ? ['auth', 'outbound_auth'] : ['aors'];
            $references = implode(' OR ', array_map(
                fn (string $field): string => "EXISTS (SELECT 1 FROM unnest(string_to_array(e.{$field}, ',')) AS ref(value) WHERE btrim(ref.value) = {$table}.id)",
                $fields,
            ));
            $query->whereExists(function (Builder $endpoints) use ($tenant, $references): void {
                $endpoints->selectRaw('1')->from('ps_endpoints as e')->where('e.context', $tenant->context)->whereRaw('('.$references.')');
            });
            $query->whereNotExists(function (Builder $endpoints) use ($tenant, $references): void {
                $endpoints->selectRaw('1')->from('ps_endpoints as e')->whereRaw("COALESCE(e.context, '') <> ?", [$tenant->context])->whereRaw('('.$references.')');
            });
        }

        return $query;
    }
}
