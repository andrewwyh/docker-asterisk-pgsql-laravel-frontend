<?php

namespace Tests\Feature;

use App\Models\SipTrunk;
use App\Models\Tenant;
use App\Models\User;
use App\Services\SipConfiguration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SipTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $abc;

    private Tenant $xyz;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['trunks.hosts' => ['example.org']]);
        $this->abc = Tenant::factory()->create(['context' => 'abc']);
        $this->xyz = Tenant::factory()->create(['context' => 'xyz']);
        $this->admin = User::factory()->create();
        $this->abc->members()->attach($this->admin, ['role' => 'admin']);
        $this->actingAs($this->admin);
    }

    private function trunk(): SipTrunk
    {
        $this->post(route('sip.save', [$this->abc, 'trunks']), [
            'name' => 'Example', 'host' => 'example.org', 'username' => 'test21', 'password' => 'private-sip-value',
            'port' => 5061, 'mode' => 'provider', 'enabled' => 1,
        ])->assertSessionHasNoErrors()->assertRedirect();

        return SipTrunk::firstOrFail();
    }

    public function test_only_admins_manage_and_password_is_never_displayed(): void
    {
        $trunk = $this->trunk();
        $this->assertNotSame('private-sip-value', $trunk->getRawOriginal('password'));
        $this->get(route('sip.index', [$this->abc, 'trunks', 'edit' => $trunk->id]))->assertOk()->assertSee('Example')->assertDontSee('private-sip-value');
        $this->get(route('sip.index', [$this->xyz, 'trunks']))->assertForbidden();
        $this->abc->members()->updateExistingPivot($this->admin, ['role' => 'viewer']);
        $this->get(route('sip.index', [$this->abc, 'trunks']))->assertOk()->assertDontSee('test21')->assertDontSee('Add trunk');
        $this->delete(route('sip.destroy', [$this->abc, 'trunks', $trunk->id]))->assertForbidden();
        $this->post(route('sip.save', [$this->abc, 'inbound']))->assertForbidden();
    }

    public function test_exact_outbound_and_inbound_and_pattern_conflicts(): void
    {
        $trunk = $this->trunk();
        $out = route('sip.save', [$this->abc, 'outbound']);
        $this->post($out, ['trunk_id' => $trunk->id, 'digits' => '9100', 'strip' => 1])->assertSessionHasNoErrors();
        $this->post($out, ['trunk_id' => $trunk->id, 'digits' => '91XX', 'strip' => 1])->assertSessionHasErrors('sip');
        $this->post($out, ['trunk_id' => $trunk->id, 'digits' => '9,Hangup', 'strip' => 1])->assertSessionHasErrors('digits');
        $this->post(route('sip.save', [$this->abc, 'inbound']), ['trunk_id' => $trunk->id, 'destination' => '100'])->assertSessionHasNoErrors();
        $this->get($out)->assertOk()->assertSee('9100')->assertSee('<code>100</code>', false);
        $this->get(route('sip.index', [$this->abc, 'inbound']))->assertOk()->assertSee('All unmatched calls');
    }

    public function test_grant_limits_and_revocation(): void
    {
        $trunk = $this->trunk();
        $this->xyz->members()->attach($this->admin, ['role' => 'admin']);
        $out = route('sip.save', [$this->xyz, 'outbound']);
        $data = ['trunk_id' => $trunk->id, 'digits' => '9100', 'strip' => 1];
        $this->post($out, $data)->assertNotFound();
        $this->post(route('sip.save', [$this->abc, 'trunks']), ['share' => 1, 'trunk_id' => $trunk->id, 'context' => 'xyz', 'prefix' => '10', 'did' => '456'])->assertSessionHasNoErrors();
        $this->get(route('sip.index', [$this->xyz, 'trunks']))->assertOk()->assertSee('Example')->assertDontSee('example.org:5061')->assertDontSee('test21');
        $this->post($out, $data + ['prepend' => '8'])->assertSessionHasErrors('sip');
        $this->post($out, $data)->assertSessionHasNoErrors();
        $this->post(route('sip.save', [$this->xyz, 'inbound']), ['trunk_id' => $trunk->id, 'destination' => '100'])->assertSessionHasErrors('sip');
        $this->delete(route('sip.destroy', [$this->xyz, 'trunks', $trunk->id]))->assertNotFound();
        $this->delete(route('sip.destroy', [$this->abc, 'trunks', DB::table('sip_grants')->value('id')]), ['revoke' => 1])->assertRedirect();
        $this->assertDatabaseCount('sip_routes', 0);
    }

    public function test_compiled_trunk_routes_and_peer_registration(): void
    {
        if (getenv('REALTIME_INTEGRATION') !== 'true') {
            $this->markTestSkipped('Requires fixture.');
        }
        config([
            'realtime.enabled' => true,
            'database.connections.asterisk.host' => 'pbx-fixture',
            'database.connections.asterisk.database' => 'realtime_fixture',
            'database.connections.asterisk.username' => 'fixture_reader',
            'database.connections.asterisk.password' => '',
        ]);
        DB::purge('asterisk');
        $trunk = $this->trunk();
        $this->post(route('sip.save', [$this->abc, 'trunks']), [
            'name' => 'Peer', 'username' => 'peer-test', 'password' => 'peer-password-test',
            'port' => 5061, 'mode' => 'peer', 'enabled' => 1,
        ])->assertSessionHasNoErrors();
        $this->post(route('sip.save', [$this->abc, 'outbound']), [
            'trunk_id' => $trunk->id, 'digits' => '9100', 'strip' => 1, 'overrides' => '100=789',
        ])->assertSessionHasNoErrors();
        $this->post(route('sip.save', [$this->abc, 'inbound']), [
            'trunk_id' => $trunk->id, 'destination' => '777',
        ])->assertSessionHasNoErrors();
        $configuration = app(SipConfiguration::class)->compile();
        $rows = $configuration['rows'];
        $this->assertSame('sip:test21@example.org:5061', $rows['ps_registrations'][0]['client_uri']);
        $this->assertSame('peer-test-auth', $rows['ps_endpoints'][1]['auth']);
        $steps = collect($rows['extensions']);
        $this->assertSame('PJSIP/${EXTEN:1}@'.$trunk->pbxId().',30,i', $steps->where('exten', '9100')->firstWhere('app', 'Dial')['appdata']);
        $this->assertSame('abc,777,1', $steps->firstWhere('app', 'Goto')['appdata']);
        $this->assertStringContainsString('100_abc', $steps->firstWhere('app', 'ExecIf')['appdata']);
        $this->assertTrue($configuration['revision'] > 0);
        DB::purge('asterisk');
    }

    public function test_apply_requires_permission_and_current_revision(): void
    {
        $this->trunk();
        $url = route('sip.apply', [$this->abc, 'trunks']);
        $this->get(route('sip.index', [$this->abc, 'trunks']))->assertOk()->assertSee('Pending changes')->assertSee('Apply Changes');
        $this->post($url, ['revision' => 999])->assertSessionHasErrors('apply');
        $revision = DB::table('audit_events')->max('id');
        $this->post($url, ['revision' => $revision])->assertSessionHasErrors('apply');
        $this->abc->members()->updateExistingPivot($this->admin, ['role' => 'viewer']);
        $this->post($url, ['revision' => $revision])->assertForbidden();
    }

    public function test_pending_changes_from_another_tenant_require_platform_access(): void
    {
        $this->trunk();
        $revision = DB::table('audit_events')->insertGetId([
            'tenant_id' => $this->xyz->id, 'action' => 'sip.trunk.saved', 'details' => '{}', 'created_at' => now(),
        ]);
        $this->post(route('sip.apply', [$this->abc,'trunks']), ['revision' => $revision])->assertForbidden();
    }
}
