"""Check local Docker image layers before publication. Never print matching values."""
import hashlib
import json
import re
import subprocess
import sys
import tarfile
import tempfile
from pathlib import Path, PurePosixPath

SENSITIVE_FILE = re.compile(
    r"(^|/)(\.env(\..*)?|auth\.json|res_pgsql\.conf|id_rsa|id_ed25519|"
    r"[^/]+\.(key|p12|pfx|sqlite3?|sqlite-wal|sqlite-shm))$"
)
TOKEN = re.compile(
    rb"-----BEGIN (?:[A-Z0-9 ]+ )?PRIVATE KEY-----\s+[A-Za-z0-9+/]{24}"
    rb"|gh[pousr]_[A-Za-z0-9]{35}|github_pat_[A-Za-z0-9_]{40}"
    rb"|dckr_pat_[A-Za-z0-9_-]{20}|(?<![A-Z0-9])AKIA[A-Z0-9]{16}(?![A-Z0-9])"
)


def configured_values():
    values = set()
    for path in map(Path, (".env", "laravel-admin/.env", "asterisk/config/res_pgsql.conf")):
        if not path.exists():
            continue
        for line in path.read_bytes().splitlines():
            key, _, value = line.partition(b"=")
            value = value.strip().strip(b"'\"")
            if (not key.lstrip().startswith((b"#", b";")) and len(value) >= 8
                    and re.search(rb"pass|secret|token|app_key", key, re.I)):
                values.add(value)
    return values


def check_contents(stream, name, values):
    # Debian GnuTLS embeds test keys. Only accept verified package binaries.
    if name.startswith("usr/lib/x86_64-linux-gnu/libgnutls.so."):
        digest = hashlib.sha256()
        while chunk := stream.read(1024 * 1024):
            digest.update(chunk)
        if digest.hexdigest() not in {
            "4b14edde42e7cbeefd8a6d88d035e096f2e6412a535388bb1d073a1c196e2822",
            "779b25d20249988bea2c1aa6bbeb218f5ae7ea8a9d30ce4f54ea37372965cc4b",
        }:
            raise SystemExit(f"Review new GnuTLS binary {name!r} before publishing.")
        return
    overlap = max([256, *map(len, values)])
    tail = b""
    while chunk := stream.read(1024 * 1024):
        data = tail + chunk
        if TOKEN.search(data) or any(value in data for value in values):
            raise SystemExit(f"Possible secret in {name!r}. Publication stopped.")
        tail = data[-overlap:]


def check_archive(archive, values):
    manifests = json.load(archive.extractfile("manifest.json"))
    if not manifests:
        raise SystemExit("Empty Docker archive")
    for manifest in manifests:
        check_contents(archive.extractfile(manifest["Config"]), "image metadata", values)
        if not manifest["Layers"]:
            raise SystemExit("No image layers found")
        for layer in manifest["Layers"]:
            with tarfile.open(fileobj=archive.extractfile(layer), mode="r|*",
                              bufsize=256 * 1024) as files:
                for entry in files:
                    if not entry.isfile():
                        continue
                    name = str(PurePosixPath(entry.name))
                    if (SENSITIVE_FILE.search(name) and name != "var/www/html/.env.testing"
                            or name.startswith("var/www/html/storage/") and not name.endswith("/.gitignore")):
                        raise SystemExit(f"Unexpected file {name!r}. Publication stopped.")
                    check_contents(files.extractfile(entry), name, values)


if __name__ == "__main__":
    image = sys.argv[1]
    print(f"Scanning {image}", flush=True)
    with tempfile.TemporaryFile() as saved:
        subprocess.run(["docker", "image", "save", image], stdout=saved, check=True)
        saved.seek(0)
        with tarfile.open(fileobj=saved) as archive:
            check_archive(archive, configured_values())
