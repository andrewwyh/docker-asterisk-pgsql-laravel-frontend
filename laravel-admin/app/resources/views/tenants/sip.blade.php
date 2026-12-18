@extends('layouts.app')
@php
    $pages = ['trunks'=>'SIP Trunks','inbound'=>'Inbound Routes','outbound'=>'Outbound Routes'];
    $manage = auth()->user()->can('managePjsip', $tenant);
@endphp
@section('title', $pages[$page].' · '.$tenant->name)
@section('content')
<a href="{{ route('tenants.show', $tenant) }}">← {{ $tenant->name }}</a>
<p class="eyebrow">SIP ROUTING · {{ $tenant->context }}</p>
<h1>{{ $pages[$page] }}</h1>
<nav class="actions">@foreach($pages as $key=>$label)
<a href="{{ route('sip.index', [$tenant,$key]) }}" @if($key===$page) aria-current="page" @endif>{{ $label }}</a>
@endforeach</nav>
<section class="panel" id="deployment" aria-live="polite">
<strong>{{ $deployment['pending'] ? 'Pending changes' : ($deployment['checked'] ? 'No pending changes' : 'Deployment status unknown') }}</strong>
<p>{{ $deployment['message'] }}</p>
@if($manage && $deployment['pending'])
@if(!$deployment['allowed'])
<p>A platform administrator must apply the pending changes across tenants.</p>
@else
<form method="post" action="{{ route('sip.apply',[$tenant,$page]) }}">
@csrf
<input type="hidden" name="revision" value="{{ $deployment['revision'] }}">
@if($deployment['global'])<p>This will apply all pending SIP changes across tenants.</p>@endif
<button @disabled(in_array($deployment['result'],['offline','applying']))>Apply Changes</button>
</form>
@endif
@endif
</section>
<section class="panel">
@if($page==='trunks')
@if($trunks->isEmpty())<p>No trunks configured or shared with this tenant.</p>
@else
<div class="table-scroll"><table><thead><tr><th>Trunk</th><th>Connection</th><th>Configuration</th><th>Last PBX check</th><th>Access</th>@if($manage)<th>Manage</th>@endif</tr></thead><tbody>
@foreach($trunks as $trunk)
<tr><td>{{ $trunk->name }}</td><td>{{ $trunk->mode==='peer' ? 'Remote PBX registers here' : 'Provider · UDP' }}
@if($trunk->tenant_id===$tenant->id && $manage && $trunk->host)<br>{{ $trunk->host }}:{{ $trunk->port }}@endif</td>
<td>{{ $trunk->enabled ? 'Enabled' : 'Disabled' }}</td>
<td data-registration="{{ $trunk->id }}">{{ $deployment['checked'] ? ($deployment['states'][$trunk->pbxId()] ?? 'Not loaded') : ($trunk->status ?? 'Unknown') }}<br><small>{{ $deployment['checked'] ? now()->setTimestamp($deployment['checked'])->diffForHumans() : $trunk->checked_at?->diffForHumans() }}</small></td>
<td>@if($grant=$received->get($trunk->id))Shared<br>DID {{ $grant->did ?? '—' }} · Prefix {{ $grant->prefix ?? '—' }}@else Owner @endif</td>
@if($manage)<td>@if(!$grant)@include('tenants.sip-actions',['id'=>$trunk->id])@endif</td>@endif</tr>
@endforeach
</tbody></table></div>
@endif
@else
@if($routes->isEmpty())<p>No {{ $page }} routes configured.</p>
@else
<div class="table-scroll"><table><thead><tr><th>Trunk</th>
@if($page==='inbound')<th>Incoming DID</th><th>Local extension</th>
@else<th>Dial pattern</th><th>Strip</th><th>Prepend</th><th>Sent to provider</th><th>Caller ID</th>@endif
@if($manage)<th>Manage</th>@endif</tr></thead><tbody>
@foreach($routes as $row)
<tr><td>{{ $trunks[$row->trunk_id]->name }}</td>
@if($page==='inbound')<td>{{ $row->digits==='*' ? 'All unmatched calls' : $row->digits }}</td><td>{{ $row->destination }}</td>
@else<td>{{ $row->digits }}</td><td>{{ $row->strip }}</td><td>{{ $row->prepend ?? '—' }}</td>
<td><code>{{ $row->prepend.substr($row->digits,$row->strip) }}</code></td>
<td>{{ $row->caller_id ?? $received->get($row->trunk_id)?->caller_id ?? $trunks[$row->trunk_id]->caller_id ?? 'Provider default' }}</td>@endif
@if($manage)<td>@include('tenants.sip-actions',['id'=>$row->id])</td>@endif</tr>
@endforeach
</tbody></table></div>
@endif
@endif
<p class="muted">Apply Changes publishes saved settings to PostgreSQL. Routine route edits require no reload.</p>
</section>
@if($manage && ($page==='trunks' || $trunks->isNotEmpty()))
<section class="panel form-panel" id="editor">
<h2>{{ $edit ? 'Edit' : 'Add' }} {{ ['trunks'=>'trunk','inbound'=>'inbound route','outbound'=>'outbound route'][$page] }}</h2>
<form method="post" action="{{ route('sip.save',[$tenant,$page]) }}">@csrf
@if($edit)<input type="hidden" name="id" value="{{ $edit->id }}">@endif
@if($page==='trunks')
<label>Trunk name<input name="name" required maxlength="48" value="{{ old('name',$edit?->name) }}"></label>
<label>Registration direction<select name="mode">
<option value="provider">Register to provider or remote PBX</option>
<option value="peer" @selected(old('mode',$edit?->mode)==='peer')>Remote PBX registers here</option>
</select></label>
<label>Approved registrar<select name="host"><option value="">None for incoming registration</option>
@foreach(config('trunks.hosts') as $host)<option @selected(old('host',$edit?->host)===$host)>{{ $host }}</option>@endforeach
</select></label>
@if(!config('trunks.hosts'))<p class="muted">Set SIP_TRUNK_HOSTS to allow outbound registration.</p>@endif
<label>Provider UDP port<input type="number" name="port" min="1" max="65535" required value="{{ old('port',$edit?->port ?? 5061) }}"></label>
<label>SIP username<input name="username" required autocomplete="off" value="{{ old('username',$edit?->username) }}"></label>
<label>Authentication username (defaults to SIP username)<input name="auth_username" value="{{ old('auth_username',$edit?->auth_username) }}"></label>
<label>Password {{ $edit ? '(leave blank to keep)' : '' }}<input type="password" autocomplete="new-password" name="password" @required(!$edit)></label>
<label>Default caller ID<input name="caller_id" value="{{ old('caller_id',$edit?->caller_id) }}"></label>
<label>Configuration<select name="enabled"><option value="0">Disabled</option><option value="1" @selected(old('enabled',$edit?->enabled))>Enabled</option></select></label>
@else
<label>Trunk<select name="trunk_id" required><option value="">Choose a trunk</option>
@foreach($trunks as $trunk)<option value="{{ $trunk->id }}" @selected(old('trunk_id',$edit?->trunk_id)==$trunk->id)>{{ $trunk->name }} {{ $trunk->enabled ? '' : '(disabled)' }}</option>@endforeach
</select></label>
@if($page==='inbound')
<label>Incoming DID (leave blank for all unmatched calls)<input name="digits" value="{{ old('digits',$edit?->digits==='*' ? '' : $edit?->digits) }}"></label>
<label>Local extension<input name="destination" required placeholder="100" value="{{ old('destination',$edit?->destination) }}"></label>
@else
<label>Dial pattern (X matches one digit)<input name="digits" required placeholder="9100" value="{{ old('digits',$edit?->digits) }}"></label>
<label>Digits to strip<input name="strip" type="number" required min="0" max="23" value="{{ old('strip',$edit?->strip ?? 1) }}"></label>
<label>Prepend<input name="prepend" value="{{ old('prepend',$edit?->prepend) }}"></label>
<p>Sent to provider <strong id="preview"></strong></p>
<script>
const form = document.currentScript.closest('form');
function previewNumber() {
    const fields = form.elements;
    document.getElementById('preview').textContent = fields.prepend.value + fields.digits.value.slice(Number(fields.strip.value)) || '—';
}
form.addEventListener('input', previewNumber);
previewNumber();
</script>
<label>Context caller ID for this route<input name="caller_id" value="{{ old('caller_id',$edit?->caller_id) }}"></label>
<label>Extension caller IDs (owner only)<input name="overrides" placeholder="100=61234567,101=61234568" value="{{ old('overrides',$edit?->overrides) }}"></label>
@endif
@endif
<div class="actions"><button>Save settings</button>@if($edit)<a href="{{ route('sip.index',[$tenant,$page]) }}">Cancel</a>@endif</div>
</form></section>
@if($page==='trunks' && ($owned=$trunks->where('tenant_id',$tenant->id))->isNotEmpty())
<section class="panel form-panel"><h2>Share a trunk</h2>
@foreach($grants as $grant)
<form method="post" action="{{ route('sip.destroy',[$tenant,$page,$grant->id]) }}" onsubmit="return confirm('Remove this grant and its routes?')">@csrf @method('DELETE')
<p>{{ $trunks[$grant->trunk_id]->name }} → {{ $grant->context }} · DID {{ $grant->did ?? '—' }} · Prefix {{ $grant->prefix ?? '—' }}</p>
<button class="secondary" name="revoke" value="1">Revoke access</button></form>
@endforeach
<form method="post" action="{{ route('sip.save',[$tenant,$page]) }}">@csrf
<label>Owned trunk<select name="trunk_id">@foreach($owned as $trunk)<option value="{{ $trunk->id }}">{{ $trunk->name }}</option>@endforeach</select></label>
<label>Recipient context<input name="context" required></label>
<label>Incoming DID<input name="did"></label>
<label>Allowed outbound prefix after number changes<input name="prefix"></label>
<label>Assigned caller ID<input name="caller_id"></label>
<button name="share" value="1">Grant access</button>
</form></section>
@endif
@endif
<script>
async function refreshDeployment() {
    try {
        const response = await fetch(location.href, {cache:'no-store'});
        if (!response.ok || response.redirected) return;
        const page = new DOMParser().parseFromString(await response.text(), 'text/html');
        const status = page.querySelector('#deployment');
        if (!status) return;
        const current = document.querySelector('#deployment');
        if (status.querySelector('[name=revision]')?.value && status.querySelector('[name=revision]').value !== current.querySelector('[name=revision]')?.value) {
            current.textContent = 'Saved settings changed. Refresh the page before applying.';
            return;
        }
        current.replaceWith(status);
        for (const cell of page.querySelectorAll('[data-registration]')) {
            document.querySelector('[data-registration="'+cell.dataset.registration+'"]')?.replaceWith(cell);
        }
    } finally {
        setTimeout(refreshDeployment, document.querySelector('#deployment button[disabled]') ? 3000 : 15000);
    }
}
setTimeout(refreshDeployment, 3000);
</script>
@endsection
