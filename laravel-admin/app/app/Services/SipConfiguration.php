<?php

namespace App\Services;

use App\Models\SipTrunk;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SipConfiguration
{
    public function compile(): array
    {
        $db = DB::connection('sqlite');

        return $db->transaction(function () use ($db) {
            $contexts = Tenant::pluck('context', 'id');
            $rows = array_fill_keys(['ps_auths', 'ps_aors', 'ps_endpoints', 'ps_registrations', 'extensions'], []);
            foreach (SipTrunk::where('enabled', true)->orderBy('id')->get() as $trunk) {
                $in = 'sip_in_'.$trunk->id;
                $this->connection($rows, $trunk, $in);
                $fallback = null;
                $grants = $db->table('sip_grants')->where('trunk_id', $trunk->id)->get()->keyBy('tenant_id');
                $routes = $db->table('sip_routes')->where('trunk_id', $trunk->id)->orderBy('id')->get();
                foreach ($routes as $route) {
                    $context = $contexts[$route->tenant_id];
                    $grant = $grants->get($route->tenant_id);
                    if ($route->tenant_id !== $trunk->tenant_id && ! $grant) {
                        throw new RuntimeException('Missing trunk grant.');
                    }
                    if ($route->direction === 'outbound') {
                        $this->outbound($rows, $trunk, $route, $context, $grant);
                        continue;
                    }
                    if ($grant && $grant->did !== $route->digits) {
                        throw new RuntimeException('DID outside the grant.');
                    }
                    $target = "$context,$route->destination,1";
                    if ($route->digits === '*') {
                        $fallback = $target;
                    } else {
                        $this->step($rows, $in, $route->digits, 1, 'Goto', $target);
                    }
                }
                foreach ($grants as $grant) {
                    if ($grant->did !== null && ! $routes->where('direction', 'inbound')->containsStrict('digits', $grant->did)) {
                        $this->step($rows, $in, $grant->did, 1, 'Hangup');
                    }
                }
                $defaults = ['s', '_[0-9+*#]!'];
                if ($trunk->mode === 'provider' && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]+$/D', $trunk->username) && ! ctype_digit($trunk->username)) {
                    $defaults[] = $trunk->username;
                }
                foreach ($defaults as $exten) {
                    $this->step($rows, $in, $exten, 1, $fallback ? 'Goto' : 'Hangup', $fallback ?? '');
                }
            }

            return ['rows' => $rows, 'revision' => (int) $db->table('audit_events')->where('action', 'like', 'sip.%')->max('id')];
        });
    }

    private function connection(array &$rows, SipTrunk $trunk, string $context): void
    {
        $id = $trunk->pbxId();
        $auth = "$id-auth";
        if (strlen($trunk->username) > 40 || strlen($trunk->auth_username) > 40 || strlen($trunk->password) > 80 || strlen($trunk->host ?? '') > 40) {
            throw new RuntimeException('Trunk fields exceed the Realtime schema limits.');
        }
        $rows['ps_auths'][] = ['id' => $auth, 'auth_type' => 'userpass', 'username' => $trunk->auth_username, 'password' => $trunk->password];
        $endpoint = [
            'id' => $id, 'context' => $context, 'transport' => 'transport-udp', 'aors' => $id,
            'disallow' => 'all', 'allow' => 'alaw,ulaw', 'direct_media' => 'no',
            'rtp_symmetric' => 'yes', 'force_rport' => 'yes', 'rewrite_contact' => 'yes',
        ];
        if ($trunk->mode === 'peer') {
            $rows['ps_endpoints'][] = $endpoint + ['identify_by' => 'auth_username,username', 'auth' => $auth];
            $rows['ps_aors'][] = ['id' => $id, 'max_contacts' => 1, 'remove_existing' => 'yes'];

            return;
        }
        if (! in_array($trunk->host, config('trunks.hosts'), true)) {
            throw new RuntimeException('Registrar is no longer approved.');
        }
        $server = "$trunk->host:$trunk->port";
        $rows['ps_aors'][] = ['id' => $id, 'contact' => "sip:$server"];
        $rows['ps_endpoints'][] = $endpoint + [
            'identify_by' => 'ip', 'outbound_auth' => $auth, 'from_user' => $trunk->username,
            'from_domain' => $trunk->host, 'send_pai' => 'yes',
        ];
        $rows['ps_registrations'][] = [
            'id' => $id, 'endpoint' => $id, 'line' => 'yes', 'transport' => 'transport-udp',
            'outbound_auth' => $auth, 'server_uri' => "sip:$server", 'client_uri' => "sip:$trunk->username@$server",
            'contact_user' => $trunk->username, 'retry_interval' => 60, 'max_retries' => 3, 'max_random_initial_delay' => 1,
        ];
    }

    private function step(array &$rows, string $context, string $exten, int $priority, string $app, string $appdata = ''): void
    {
        $rows['extensions'][] = compact('context', 'exten', 'priority', 'app', 'appdata');
    }

    private function outbound(array &$rows, SipTrunk $trunk, object $route, string $context, ?object $grant): void
    {
        $pattern = $route->digits;
        if ($grant && ($grant->prefix === null || ! str_starts_with($route->prepend.substr($pattern, $route->strip), $grant->prefix))) {
            throw new RuntimeException('Destination outside the grant.');
        }
        $match = str_contains($pattern, 'X') ? '_'.$pattern : $pattern;
        $caller = ($grant ? $grant->caller_id : $route->caller_id) ?? $trunk->caller_id;
        $priority = 1;
        $this->step($rows, $context, $match, $priority++, 'NoOp', 'SIP outbound');
        if ($caller !== null) {
            $this->step($rows, $context, $match, $priority++, 'Set', "CALLERID(num)=$caller");
        }
        if (! $grant && $route->overrides) {
            foreach (explode(',', $route->overrides) as $override) {
                [$extension, $number] = explode('=', $override);
                $endpoint = $extension.'_'.$context;
                if (! DB::connection('asterisk')->table('ps_endpoints')->where(['id' => $endpoint, 'context' => $context])->select('id')->exists()) {
                    throw new RuntimeException("Unknown caller ID endpoint in $context.");
                }
                $this->step($rows, $context, $match, $priority++, 'ExecIf', '$["${CHANNEL(endpoint)}" = "'.$endpoint.'"]?Set(CALLERID(num)='.$number.')');
            }
        }
        $target = $route->prepend.'${EXTEN:'.$route->strip.'}';
        $this->step($rows, $context, $match, $priority++, 'Dial', "PJSIP/$target@".$trunk->pbxId().',30,i');
        $this->step($rows, $context, $match, $priority, 'Hangup');
    }
}
