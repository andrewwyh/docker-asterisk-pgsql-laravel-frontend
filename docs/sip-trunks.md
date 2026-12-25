# Tenant-managed SIP trunks

Laravel holds the draft configuration in SQLite. Apply Changes publishes the enabled trunks into PostgreSQL. The Asterisk worker uses the credentials in /etc/asterisk/res_pgsql.conf. Laravel does not need new PostgreSQL write permissions. Provision outbound and inbound registrations separately if both PBXs register to each other.

| Change | How it takes effect |
| --- | --- |
| Existing context routes, DID, caller ID and strip/prepend edits | Asterisk looks up the steps in extensions. No reload. |
| Endpoint, authentication and AOR records | Realtime lookups in ps_endpoints, ps_auths and ps_aors. No PJSIP core reload. |
| Provider password or authentication username alone | The worker sends a register command for that registration. This renews its provider binding. |
| Provider registration added, removed or changed | The worker reloads res_pjsip_outbound_registration.so to reconcile ps_registrations. Asterisk reuses unchanged sessions. |
| Inbound context added or removed | The worker regenerates the names and Realtime switches in inbound.conf and reloads the dialplan. The routing steps stay in PostgreSQL. |

A deployment never requests a channel hangup or PBX restart. An established bridge can continue across a route edit. Calls still stepping through a dialplan may read a new priority after commit. Removing a trunk or changing registration can affect new calls. Schedule disruptive changes accordingly.

Outbound registration uses the Contact line parameter to identify returning calls. Confirm the provider preserves it. No provider IP ranges are inferred or added to ps_endpoint_id_ips. Incoming peer registration uses a dedicated authenticated peer and dynamic AOR. The UI distinguishes provider registration from an incoming peer contact.

## Avenum test routes

Tenant `abc` owns `avenum-test`. This PBX registers to the provider over UDP. Keep credentials out of the dialplan and repository.

| Origin | Dialed digits | Action |
| --- | --- | --- |
| Internal phone in abc | 100 | Ring local extension 100 in abc. No trunk access. |
| Internal phone in abc | 9100 | Match exactly 9100, strip one leading 9 and dial the provider number 100. Expect the provider's hello-world recording. |
| Identified inbound call on avenum-test | Any, including 9100 or missing DID | Always route to local extension 100 in abc. Ignore the incoming digits. |

Only the internal context can invoke the outbound rule. Send the stripped digits directly to the trunk, never back through local extension matching. If the trunk fails, terminate the attempt without falling back to local 100. If local 100 is unavailable, never forward the inbound call back to the trunk.

Before activation verify abc/100 rings a local phone and abc/9100 is unused. Do not install a general 9-prefix pattern. Confirm other tenants and numbers such as 9101 cannot use this route. Inbound testing awaits a provider-side trigger.

## Laravel management and activation

The tenant workspace contains SIP Trunks, Inbound Routes and Outbound Routes. Tenant administrators own and edit connections. Viewers can inspect routing. Shared tenants see the grant and can opt in by creating local routes. Each grant can allocate one DID and one outbound prefix (after strip and prepend). Revocation removes the recipient's saved routes. Use Apply Changes to activate saved settings, including revocations.

Use exact digits or a fixed-length dial pattern starting with a digit and using X for any single digit. Overlapping outbound patterns are rejected. Set an inbound DID or leave it blank for the owner's fallback. Incoming targets must already exist in Realtime. Reserve each outbound pattern when adding future internal extensions. PBX contexts must already exist. Caller ID overrides use the extension_context endpoint naming convention. Only enter provider-approved numbers. The application does not verify number ownership with the carrier.

Set SIP_TRUNK_HOSTS in laravel-admin/.env to a comma-separated list of approved provider hosts. Use a username starting with peer- for remote PBXs that register here. Use UDP and a strong unique password. Stored passwords are encrypted with the Laravel application key. Keep a backup of the application data volume and key.

From the repository root, build and migrate the admin application. These commands assume the PBX and Laravel run on the same machine.

```sh
docker compose -f laravel-admin/compose.yml build app
docker compose -f laravel-admin/compose.yml run --rm --no-deps app initialize
docker compose -f laravel-admin/compose.yml up -d app web
```

Optionally seed the existing abc test settings once, before creating other abc routes. The command reads the private test file without displaying the password.

```sh
docker compose -f laravel-admin/compose.yml exec -T app admin-entrypoint php artisan sip:import-test < .env.sip-test
```


## First installation or upgrade

For an existing database apply the idempotent metadata migration with the database owner. Fresh databases run it during initialization. The worker account needs access to sip_deployment, the relevant sequences and the five Realtime tables for the transaction. Restrict access to these tables and backups. Asterisk uses the deployed authentication password in ps_auths and an in-progress recovery snapshot can contain previous credentials.

```sh
docker compose exec -T postgres sh -c 'psql -X -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' < postgres/init/03-sip-realtime.sql
```

### Connect Laravel to the SIP worker

The Asterisk container uses host networking. Set the following in the PBX root `.env` and separately in `laravel-admin/.env` on the admin host. Use the same reachable private or Tailscale IPv4 address and port in both. Allow inbound TCP on that port only from the admin host. Keep both clocks synchronized for certificate and status checks.

```dotenv
PBX_PRIVATE_BIND_ADDRESS=100.101.102.103
SIP_APPLY_PORT=5000
```

On the PBX host, generate a dedicated self-signed certificate and token once in a new directory. If Compose already created an empty data/sip-tls mount, remove the empty directory with `sudo rmdir data/sip-tls` first. The key is owned by the Asterisk container user (UID 999).

```sh
sudo sh asterisk/scripts/create-sip-tls.sh data/sip-tls
```

Set `SIP_APPLY_TOKEN` in both ignored env files to the same value from `data/sip-tls/token` using a secure transfer. Set `SIP_APPLY_ENABLED=true` only in the PBX root env file. Keep the key on the PBX. Securely copy **only cert.pem** into `laravel-admin/sip-tls/cert.pem` on the admin host. For a single host run from the repository root

```sh
mkdir -p laravel-admin/sip-tls
cp data/sip-tls/cert.pem laravel-admin/sip-tls/
```

Laravel verifies the worker certificate using the fixed TLS name `sip-worker` and the local certificate copy. Rotate both copies before expiry (825 days). Both status and apply requests send the token line followed by one JSON line over TLS. The worker acknowledges acceptance before performing deployment. The UI polls for the result. A missing certificate, invalid token or unreachable worker leaves the UI offline. Saving settings remains available.

Rebuild and recreate the admin app on its host with `docker compose -f laravel-admin/compose.yml up -d --build app`. On the PBX host run these commands from the repository root for local builds. For Docker Hub deployments, use the [release guide](docker-hub.md) to deploy the updated images when idle.

```sh
docker compose build asterisk
docker compose exec asterisk asterisk -rx 'core show channels count'
# Replace the container only when idle to load the new mappings.
docker compose up -d --no-deps --force-recreate asterisk
```

During the one-time migration from file-based trunks, registrations resume after the first successful Apply. The old generated files are no longer included. Protect any retained copies as credentials. Run the following preflight on the same host to check the PostgreSQL transaction without committing it.

```sh
docker compose -f laravel-admin/compose.yml exec -T app admin-entrypoint php artisan sip:export |
  python3 asterisk/scripts/sip-managed.py check
```

Select **Apply Changes** on the tenant's SIP pages. Tenant administrators can publish when all pending edits are their own tenant's. A platform administrator must publish pending changes across tenants. Refresh the page after another administrator saves changes. The worker checks registration status every ten seconds.

The same button works across hosts. Keep the existing private PostgreSQL connection configured for Laravel validation. The CLI export contains plaintext credentials. Never print or retain it.

## Verification and recovery

```sh
docker compose exec asterisk asterisk -rx 'pjsip show registrations'
docker compose exec asterisk asterisk -rx 'dialplan show abc'
docker compose exec asterisk asterisk -rx 'realtime load extensions exten 9100'
```

The dialplan display shows the Realtime switch. Inspect the database for the individual steps. Apply uses row identities and PostgreSQL xmin to reject externally modified records and conflicting routes. Keep sip_deployment together with its PBX database. A logical restore can invalidate xmin values. Reconcile ownership before applying after a restore.

A validation failure rolls back the entire transaction. If a changed registration fails after commit, the worker uses the saved recovery snapshot to restore the previous rows. This is a compensating transaction. New lookups can see the candidate during verification. A worker-enabled startup recovers interrupted deployments before starting Asterisk. If rollback verification fails, inspect the registration state and database before retrying. For a deliberate reversal, restore the desired settings in Laravel and apply again.
