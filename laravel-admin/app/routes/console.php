<?php

use App\Models\SipTrunk;
use App\Services\SipConfiguration;
use Illuminate\Support\Facades\Artisan;

Artisan::command('sip:export {--check}', function (SipConfiguration $configuration) {
    if (! $this->option('check') && stream_isatty(STDOUT)) {
        $this->error('The export contains secrets. Pipe it to the PBX installer.');

        return 1;
    }
    try {
        $bundle = $configuration->compile();
        if ($this->option('check')) {
            $this->info(count($bundle['rows']['ps_endpoints']).' enabled trunks validated.');
        } else {
            fwrite(STDOUT, json_encode($bundle, JSON_THROW_ON_ERROR));
        }
    } catch (Throwable $e) {
        $this->error(get_class($e) === RuntimeException::class ? $e->getMessage() : 'Unable to compile SIP configuration. Check PBX permissions and connectivity.');

        return 1;
    }
})->purpose('Validate trunk configuration or export it privately to the PBX');

Artisan::command('sip:status', function () {
    $reports = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    foreach (SipTrunk::where('enabled', true)->get() as $trunk) {
        $state = $reports[$trunk->pbxId()] ?? 'Unknown';
        if (! in_array($state, ['Registered', 'Unregistered', 'Rejected', 'Unknown', 'Stopped'], true)) {
            continue;
        }
        $trunk->update(['status' => $state, 'checked_at' => now()]);
    }
})->purpose('Record a registration snapshot from the PBX');

Artisan::command('sip:import-test', function () {
    // Read the existing private overlay via stdin, never argv or a public form.
    $env = parse_ini_string(stream_get_contents(STDIN), false, INI_SCANNER_RAW);
    $tenant = App\Models\Tenant::where('context', 'abc')->firstOrFail();
    $host = $env['SIP_PROVIDER_HOST'] ?? '';
    if ($host !== 'a.avenum.com.my' || ! in_array($host, config('trunks.hosts'), true)
        || ($env['SIP_PROVIDER_PORT'] ?? '') !== '5061' || ($env['SIP_PROVIDER_TRANSPORT'] ?? '') !== 'udp') {
        $this->error('Expected the approved UDP test provider on port 5061.');

        return 1;
    }
    foreach (['USERNAME', 'AUTH_USERNAME', 'PASSWORD'] as $key) {
        if (! preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $env['SIP_PROVIDER_'.$key] ?? '')) {
            $this->error('Invalid test credentials.');

            return 1;
        }
    }
    $db = $tenant->getConnection();
    $db->transaction(function () use ($tenant, $host, $env, $db) {
        if (SipTrunk::where('username', $env['SIP_PROVIDER_USERNAME'])->exists()
            || $db->table('sip_routes')->where('tenant_id', $tenant->id)->exists()) {
            throw new RuntimeException('Existing trunk or tenant routes. No data imported.');
        }
        $trunk = SipTrunk::create([
            'tenant_id' => $tenant->id, 'name' => 'avenum-test', 'enabled' => true, 'mode' => 'provider',
            'host' => $host, 'port' => 5061, 'username' => $env['SIP_PROVIDER_USERNAME'],
            'auth_username' => $env['SIP_PROVIDER_AUTH_USERNAME'], 'password' => $env['SIP_PROVIDER_PASSWORD'],
        ]);
        $ids = ['tenant_id' => $tenant->id, 'trunk_id' => $trunk->id];
        $db->table('sip_routes')->insert($ids + ['direction'=>'outbound','digits'=>'9100','strip'=>1]);
        $db->table('sip_routes')->insert($ids + ['direction'=>'inbound','digits'=>'*','destination'=>'100']);
        $db->table('audit_events')->insert([
            'tenant_id'=>$tenant->id,'action'=>'sip.test.imported','details'=>json_encode($ids),'created_at'=>now(),
        ]);
    });
    $this->info('Imported test settings into abc. PBX unchanged.');
})->purpose('Seed the abc test trunk and routes once from the private test overlay');
