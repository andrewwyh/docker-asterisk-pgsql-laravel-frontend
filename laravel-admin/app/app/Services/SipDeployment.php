<?php

namespace App\Services;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class SipDeployment
{
    private const MESSAGES = [
        'offline' => 'PBX worker unavailable. Changes can still be saved.',
        'conflict' => 'Check for conflicting PBX records, missing destinations or changes made outside Laravel.',
        'applying' => 'Applying Realtime changes…',
        'rolled_back' => 'Verification failed. The previous configuration was restored.',
        'rollback_failed' => 'Rollback could not be verified. Check the PBX before retrying.',
        'error' => 'PBX request failed. Check the worker and retry.',
        'stale' => 'This request is out of date. Refresh the page.',
        'ready' => 'PBX worker connected.',
        'applied' => 'PBX configuration verified.',
    ];

    private function request(string $data): ?string
    {
        $address = config('trunks.address');
        $port = config('trunks.port');
        if (! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || $port < 1 || $port > 65535) {
            return null;
        }

        $token = config('trunks.token');
        if (! is_string($token) || ! preg_match('/^[!-~]{32,256}$/D', $token)) {
            return null;
        }
        $data = $token."\n".$data;
        $context = stream_context_create(['ssl' => [
            'cafile' => '/run/sip-tls/cert.pem',
            'peer_name' => 'sip-worker',
            'verify_peer' => true,
            'verify_peer_name' => true,
        ]]);
        $socket = @stream_socket_client("tls://{$address}:{$port}", $errno, $error, 2, STREAM_CLIENT_CONNECT, $context);
        if (! $socket) {
            return null;
        }

        try {
            stream_set_timeout($socket, 6);
            while ($data !== '' && ($written = @fwrite($socket, $data))) {
                $data = substr($data, $written);
            }

            return $data === '' ? (@fgets($socket, 1048578) ?: null) : null;
        } finally {
            fclose($socket);
        }
    }

    public function state(Tenant $tenant, User $user): array
    {
        $report = json_decode($this->request('{"action":"status"}'."\n") ?? '{}', true);
        $fresh = ($report['checked'] ?? 0) >= time() - 100;
        $result = $fresh ? ($report['result'] ?? 'offline') : 'offline';
        $applied = (int) ($report['revision'] ?? 0);
        $events = DB::connection('sqlite')->table('audit_events')->where('action', 'like', 'sip.%');
        $revision = (int) $events->max('id');
        $changes = $events->where('id', '>', $applied)->distinct()->pluck('tenant_id');
        $other = $changes->contains(fn ($id) => $id !== $tenant->id);
        $allowed = $user->is_platform_admin || (! $other && $user->can('managePjsip', $tenant));

        return [
            'revision' => $revision,
            'pending' => $user->is_platform_admin ? $changes->isNotEmpty() : $changes->contains($tenant->id),
            'allowed' => $allowed,
            'global' => $other && $user->is_platform_admin,
            'result' => $result,
            'message' => self::MESSAGES[$result] ?? self::MESSAGES['error'],
            'states' => $fresh ? ($report['states'] ?? []) : [],
            'checked' => $fresh ? $report['checked'] : null,
        ];
    }

    public function apply(Tenant $tenant, User $user, int $expected): void
    {
        Gate::forUser($user)->authorize('managePjsip', $tenant);
        $db = DB::connection('sqlite');
        $bundle = $db->transaction(function () use ($tenant, $user, $expected) {
            $state = $this->state($tenant, $user);
            abort_unless($state['allowed'], 403);
            if (! $state['pending'] || $expected !== $state['revision']) {
                throw ValidationException::withMessages(['apply' => 'Settings changed. Refresh before applying.']);
            }
            if (in_array($state['result'], ['applying', 'offline'], true)) {
                throw ValidationException::withMessages(['apply' => $state['message']]);
            }
            try {
                return app(SipConfiguration::class)->compile() + ['revision' => $expected];
            } catch (Throwable $e) {
                throw ValidationException::withMessages(['apply' => get_class($e) === RuntimeException::class
                    ? $e->getMessage() : 'Could not validate the saved settings against the PBX.']);
            }
        });
        $data = json_encode($bundle, JSON_THROW_ON_ERROR)."\n";
        if (strlen($data) > 1048576) {
            throw ValidationException::withMessages(['apply' => 'Configuration exceeds the worker size limit.']);
        }
        $db->table('audit_events')->insert([
            'actor_id' => $user->id, 'tenant_id' => $tenant->id, 'action' => 'pbx.apply_requested',
            'details' => json_encode(['revision' => $expected]), 'created_at' => now(),
        ]);
        if ($this->request($data) === "accepted\n") {
            return;
        }
        throw ValidationException::withMessages(['apply' => 'PBX did not acknowledge this request. Check its status before retrying.']);
    }
}
