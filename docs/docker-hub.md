# Docker Hub releases

Use Docker Compose 2.24.4 or newer for the volume overrides. Create public
repositories under `andrewwyh` for `asterisk-pbx`, `asterisk-fail2ban`,
`asterisk-admin`, and `asterisk-admin-web` before publishing. Export
`DOCKERHUB_USERNAME` on both hosts to change the namespace.

## Development host

Use a clean checkout with the project environment files configured as in
the README. The release images default to `linux/amd64` on both hosts.
Leave `DOCKER_DEFAULT_PLATFORM` unset for this deployment.

```sh
docker login -u andrewwyh
tag=$(git rev-parse --short=12 HEAD)
./scripts/images.sh check "$tag"
./scripts/images.sh build "$tag"
# Test the images before publishing
./scripts/images.sh push "$tag"
```

Use a fresh tag for each release. Push uses the existing local images.
Only the four custom images are pushed. Log rotation reuses the PBX image.

## Before a public push

Anyone can download all image layers, including application source. Review
changes to the build context before publishing. Keep production data outside
the build directories. Use private repositories if the code must stay private.

Run `./scripts/images.sh scan "$tag"` to check local images without uploading.
The push command runs the same check on **all selected images before the first
upload**. Use Python 3.9+ and allow temporary space for one Docker image archive.
The check covers image configuration, sensitive filenames, common token and
private key patterns, and literal passwords, tokens and keys of at least eight
bytes from local environment files and the PBX database configuration.
It cannot detect every secret, including encoded values and nested archives.
Direct Docker pushes bypass this check.

If a scan fails, review the reported file and rebuild from a clean context.
Deleting a file in a later layer still leaves it in the earlier layer. New
Debian GnuTLS versions may require review of embedded test keys. Verify package
integrity before updating the specific binary hashes in the scanner.

## Production host

Public images support anonymous pulls. For authenticated pulls, use a read-only Docker Hub token. Check out the matching Git revision
for the Compose files, database initialization scripts, Asterisk configuration
and Fail2ban rules. Keep environment files, TLS material and data on the host.
For an initialized installation, run from the repository root with the tag
printed by the development host's check command.

```sh
tag=$(git rev-parse --short=12 HEAD)
./scripts/images.sh check "$tag"
./scripts/images.sh deploy "$tag"
```

Append `pbx` or `admin` to any command to select one project on split hosts.
Set `PBX_PRIVATE_BIND_ADDRESS` in the root `.env` to the private or Tailscale
IPv4 address assigned to the PBX host. Both modes publish PostgreSQL on this
address and loopback.

For manual Hub deployments set `IMAGE_TAG` in the root `.env` or export it
in your shell. After first-time setup, run these commands from the repo root.

```sh
docker compose -f compose.yml -f compose.hub.yml pull
docker compose -f compose.yml -f compose.hub.yml up -d --no-build
```

Use both files for subsequent Hub deployments. Plain `docker compose up -d`
selects local images. The release script supplies the tag and both files
automatically, pulls the images and starts containers with builds disabled.

For first setup, follow the README with these substitutions. Export `IMAGE_TAG="$tag"`.
Use `docker compose -f compose.yml -f compose.hub.yml` in both the repository
root and the `laravel-admin` directory.
Replace build steps with `pull`, use `andrewwyh/asterisk-pbx:$IMAGE_TAG` for
the XML documentation copy, and add `--no-build` to up commands. Complete
the directory ownership and Laravel initialization steps before starting services.

To roll back, check out the previous compatible revision and deploy its tag.
Back up databases before migrations. Image rollback does not revert stored data.
