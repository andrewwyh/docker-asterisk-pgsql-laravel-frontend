# Docker Hub releases

Use Docker Compose 2.24.4 or newer for the volume overrides. Create private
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

## Production host

Use a read-only Docker Hub token for login. Check out the matching Git revision
for the Compose files, database initialization scripts, Asterisk configuration
and Fail2ban rules. Keep environment files, TLS material and data on the host.
For an initialized installation, run from the repository root with the tag
printed by the development host's check command.

```sh
docker login -u andrewwyh
tag=$(git rev-parse --short=12 HEAD)
./scripts/images.sh check "$tag"
./scripts/images.sh deploy "$tag"
```

Append `pbx` or `admin` to any command to select one project on split hosts.
For the private PostgreSQL port, export `PBX_REMOTE=true` and configure
`PBX_PRIVATE_BIND_ADDRESS` as in the README. Use the same setting for every deploy.
Deployment pulls all selected images (including upstream PostgreSQL for the PBX)
before starting containers with builds disabled. Keep using the release script
for updates since plain Compose commands use the development configuration.

For first setup, follow the README with these substitutions. Export `IMAGE_TAG="$tag"`.
In the root use `docker compose -f docker-compose.yml -f docker-compose.hub.yml`
and in laravel-admin use `docker compose -f compose.yml -f compose.hub.yml`.
Replace build steps with `pull`, use `andrewwyh/asterisk-pbx:$IMAGE_TAG` for
the XML documentation copy, and add `--no-build` to up commands. Complete
the directory ownership and Laravel initialization steps before starting services.

To roll back, check out the previous compatible revision and deploy its tag.
Back up databases before migrations. Image rollback does not revert stored data.
