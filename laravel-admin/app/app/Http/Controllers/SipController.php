<?php

namespace App\Http\Controllers;

use App\Models\SipTrunk;
use App\Models\Tenant;
use App\Services\SipDeployment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SipController
{
    private const NUMBER = 'regex:/^\+?[0-9]{1,24}$/D';

    public function index(Request $request, Tenant $tenant, string $page)
    {
        Gate::authorize('view', $tenant);
        $db = $tenant->getConnection();
        $trunks = SipTrunk::accessible($tenant)->orderBy('name')->get()->keyBy('id');
        $grants = $db->table('sip_grants')->whereIn('trunk_id', $trunks->where('tenant_id', $tenant->id)->keys())
            ->join('tenants', 'tenants.id', '=', 'sip_grants.tenant_id')->get(['sip_grants.*', 'tenants.context']);
        $received = $db->table('sip_grants')->where('tenant_id', $tenant->id)->get()->keyBy('trunk_id');
        $routes = $db->table('sip_routes')->where('tenant_id', $tenant->id)->where('direction', $page)
            ->whereIn('trunk_id', $trunks->keys())->orderBy('digits')->get();
        $edit = null;
        if ($request->filled('edit')) {
            Gate::authorize('managePjsip', $tenant);
            $edit = $page === 'trunks' ? $trunks->where('tenant_id', $tenant->id)->find($request->integer('edit'))
                : $routes->firstWhere('id', $request->integer('edit'));
            abort_unless($edit, 404);
        }

        $deployment = app(SipDeployment::class)->state($tenant, $request->user());

        return response()->view('tenants.sip', compact('deployment', 'tenant', 'page', 'trunks', 'routes', 'edit', 'grants', 'received'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function apply(Request $request, Tenant $tenant, string $page, SipDeployment $deployment)
    {
        $request->validate(['revision' => 'required|integer|min:1']);
        $deployment->apply($tenant, $request->user(), $request->integer('revision'));

        return redirect()->route('sip.index', [$tenant, $page]);
    }

    private function check(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['sip' => $message]);
        }
    }

    private function audit(Tenant $tenant, string $action, int $id): void
    {
        $tenant->getConnection()->table('audit_events')->insert([
            'tenant_id' => $tenant->id, 'actor_id' => auth()->id(), 'action' => 'sip.'.$action,
            'details' => json_encode(['id' => $id]), 'created_at' => now(),
        ]);
    }

    public function save(Request $request, Tenant $tenant, string $page)
    {
        Gate::authorize('managePjsip', $tenant);
        $tenant->getConnection()->transaction(function () use ($request, $tenant, $page) {
            $request->validate(['id' => 'nullable|integer|min:1']);
            $id = $request->integer('id');
            if ($page === 'trunks' && $request->has('share')) {
                $this->share($request, $tenant);
            } elseif ($page === 'trunks') {
                $trunk = $id ? SipTrunk::where('tenant_id', $tenant->id)->findOrFail($id) : new SipTrunk;
                $data = $request->validate([
                    'name' => ['required', 'string', 'max:48', Rule::unique('sqlite.sip_trunks')->where('tenant_id', $tenant->id)->ignore($trunk->id)],
                    'mode' => ['required', Rule::in(['provider', 'peer'])],
                    'username' => ['required', 'regex:/^[a-zA-Z0-9_.-]{1,40}$/D', Rule::unique('sqlite.sip_trunks')->ignore($trunk->id)],
                    'auth_username' => ['nullable', 'regex:/^[a-zA-Z0-9_.-]{1,40}$/D'],
                    'password' => [$id ? 'nullable' : 'required', 'string', 'regex:/^[a-zA-Z0-9_.@!%+~-]{1,80}$/D'],
                    'port' => 'required|integer|min:1|max:65535',
                    'caller_id' => ['nullable', self::NUMBER],
                ]);
                $provider = $data['mode'] === 'provider';
                if (! $provider) {
                    $this->check((bool) preg_match('/^peer-[a-z0-9-]+$/D', $data['username']), 'Peer usernames must start with peer- and use lowercase letters, digits or hyphens.');
                }
                $data['host'] = $provider ? $request->validate(['host' => ['required', 'string', 'max:40', 'regex:/^[a-zA-Z0-9.-]+$/D', Rule::in(config('trunks.hosts'))]])['host'] : null;
                $data['auth_username'] = $provider ? ($data['auth_username'] ?? $data['username']) : $data['username'];
                if (! isset($data['password'])) {
                    unset($data['password']);
                    $this->check($trunk->host === $data['host'] && $trunk->mode === $data['mode'] && $trunk->port == $data['port'], 'Enter a password when changing registrar or registration mode.');
                }
                $trunk->fill($data);
                $trunk->tenant_id = $tenant->id;
                $trunk->enabled = $request->boolean('enabled');
                $trunk->status = $trunk->checked_at = null;
                $trunk->save();
                $this->audit($tenant, 'trunk.saved', $trunk->id);
            } else {
                $this->route($request, $tenant, $page, $id);
            }
        });

        return redirect()->route('sip.index', [$tenant, $page])->with('status', 'Saved. Select Apply Changes to activate the settings.');
    }

    private function share(Request $request, Tenant $tenant): void
    {
        $trunk = SipTrunk::where('tenant_id', $tenant->id)->findOrFail($request->integer('trunk_id'));
        $data = $request->validate([
            'context' => 'required|string|max:32',
            'did' => ['nullable', 'required_without:prefix', self::NUMBER],
            'prefix' => ['nullable', 'required_without:did', self::NUMBER],
            'caller_id' => ['nullable', self::NUMBER],
        ]);
        $target = Tenant::where('context', $data['context'])->where('id', '!=', $tenant->id)->first();
        $this->check((bool) $target, 'Enter another tenant context.');
        $db = $tenant->getConnection();
        $existing = $db->table('sip_grants')->where('trunk_id', $trunk->id);
        $this->check(! (clone $existing)->where('tenant_id', $target->id)->exists(), 'Revoke the existing grant before replacing it.');
        if (isset($data["did"])) {
            $did = $data["did"];
            $this->check(! $existing->where('did', $did)->exists() && ! $db->table('sip_routes')->where(['trunk_id' => $trunk->id, 'direction' => 'inbound', 'digits' => $did])->exists(), 'DID already assigned.');
        }
        unset($data['context']);
        $id = $db->table('sip_grants')->insertGetId($data + ['tenant_id' => $target->id, 'trunk_id' => $trunk->id]);
        $this->audit($tenant, 'grant.created', $id);
    }

    private function route(Request $request, Tenant $tenant, string $page, int $id): void
    {
        $trunk = SipTrunk::accessible($tenant)->findOrFail($request->integer('trunk_id'));
        $db = $tenant->getConnection();
        $grants = $db->table('sip_grants')->where('trunk_id', $trunk->id);
        $grant = (clone $grants)->where('tenant_id', $tenant->id)->first();
        $routes = $db->table('sip_routes')->where('direction', $page);
        $current = (clone $routes)->where('tenant_id', $tenant->id)->where('id', $id);
        abort_if($id && ! $current->exists(), 404);
        $routes->where('id', '!=', $id);
        if ($page === 'inbound') {
            $data = $request->validate(['digits' => ['nullable', self::NUMBER], 'destination' => ['required', 'regex:/^[0-9]{1,24}$/D']]);
            $did = $data['digits'] = $data['digits'] ?? '*';
            $this->check($grant ? $grant->did === $did : ! $grants->where('did', $did)->exists(), 'This DID is not allocated to this tenant.');
            $this->check(! $routes->where('trunk_id', $trunk->id)->where('digits', $did)->exists(), 'This inbound destination already has a route.');
        } else {
            $data = $request->validate([
                'digits' => ['required', 'regex:/^[0-9][0-9X]{0,23}$/D'],
                'strip' => 'required|integer|min:0|max:23',
                'prepend' => ['nullable', 'regex:/^\+?[0-9]{0,16}$/D'],
                'caller_id' => ['nullable', self::NUMBER],
                'overrides' => ['nullable', 'string', 'max:512', 'regex:/^[0-9]{1,24}=\+?[0-9]{1,24}(,[0-9]{1,24}=\+?[0-9]{1,24})*$/D'],
            ]);
            $data += ['prepend' => null, 'caller_id' => null, 'overrides' => null];
            $this->check($data['strip'] < strlen($data['digits']), 'Leave at least one dialed digit.');
            $result = ($data['prepend'] ?? '').substr($data['digits'], $data['strip']);
            if ($grant) {
                $this->check($grant->prefix !== null && str_starts_with($result, $grant->prefix), 'The resulting number must start with the assigned prefix.');
                $this->check(empty($data['overrides']) && empty($data['caller_id']), 'Only the owner can assign caller ID on shared trunks.');
            }
            foreach ($routes->where('tenant_id', $tenant->id)->pluck('digits') as $pattern) {
                $this->check(! $this->overlaps($pattern, $data['digits']), 'This dial pattern overlaps another route.');
            }
        }
        $data += ['tenant_id' => $tenant->id, 'trunk_id' => $trunk->id, 'direction' => $page];
        if ($id) {
            $current->update($data);
        } else {
            $id = $db->table('sip_routes')->insertGetId($data);
        }
        $this->audit($tenant, $page.'.saved', $id);
    }

    private function overlaps(string $a, string $b): bool
    {
        if (strlen($a) !== strlen($b)) {
            return false;
        }
        foreach (str_split($a) as $i => $digit) {
            if ($digit !== 'X' && $b[$i] !== 'X' && $digit !== $b[$i]) {
                return false;
            }
        }

        return true;
    }

    public function destroy(Request $request, Tenant $tenant, string $page, int $id)
    {
        Gate::authorize('managePjsip', $tenant);
        $db = $tenant->getConnection();
        $db->transaction(function () use ($request, $tenant, $page, $id, $db) {
            $action = $page;
            if ($page !== 'trunks') {
                abort_unless($db->table('sip_routes')->where(['tenant_id' => $tenant->id, 'direction' => $page, 'id' => $id])->delete(), 404);
            } elseif ($request->has('revoke')) {
                $grant = $db->table('sip_grants')->find($id);
                abort_unless($grant, 404);
                SipTrunk::where('tenant_id', $tenant->id)->findOrFail($grant->trunk_id);
                $db->table('sip_routes')->where(['tenant_id' => $grant->tenant_id, 'trunk_id' => $grant->trunk_id])->delete();
                $db->table('sip_grants')->delete($id);
                $action = 'grant';
            } else {
                $trunk = SipTrunk::where('tenant_id', $tenant->id)->findOrFail($id);
                $this->check(! $db->table('sip_grants')->where('trunk_id', $id)->exists(), 'Revoke shared access first.');
                $trunk->delete();
            }
            $this->audit($tenant, $action.'.deleted', $id);
        });

        return back()->with('status','Removed. Select Apply Changes to activate the settings.');
    }
}
