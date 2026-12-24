"""Regression tests for the release gate. All images are synthetic."""
import io
import json
import runpy
import tarfile
import unittest
from pathlib import Path

check_archive = runpy.run_path(str(Path(__file__).with_name("scan-image.py")))["check_archive"]


def archive_bytes(entries):
    buffer = io.BytesIO()
    with tarfile.open(fileobj=buffer, mode="w") as archive:
        for name, data in entries.items():
            info = tarfile.TarInfo(name)
            info.size = len(data)
            archive.addfile(info, io.BytesIO(data))
    return buffer.getvalue()


def scan(files, config=b"{}"):
    manifest = [{"Config": "config", "Layers": ["first", "last"]}]
    data = archive_bytes({
        "manifest.json": json.dumps(manifest).encode(),
        "config": config,
        "first": archive_bytes(files),
        "last": archive_bytes({".wh.settings": b""}),
    })
    with tarfile.open(fileobj=io.BytesIO(data)) as archive:
        check_archive(archive, {b"synthetic-password"})


class PublicationTests(unittest.TestCase):
    def test_clean(self):
        scan({"var/www/html/storage/framework/views/.gitignore": b"*"})

    def test_earlier_layer_and_chunk_boundary(self):
        with self.assertRaisesRegex(SystemExit, "Possible secret"):
            scan({"settings": b"a" * (1024 * 1024 - 5) + b"synthetic-password"})

    def test_image_metadata(self):
        with self.assertRaisesRegex(SystemExit, "image metadata"):
            scan({}, b'{"token":"dckr_pat_' + b"x" * 30 + b'"}')

    def test_runtime_files(self):
        for path in ("var/www/html/.env", "var/www/html/storage/framework/views/x.php",
                     "etc/asterisk/res_pgsql.conf", "client.key"):
            with self.subTest(path=path), self.assertRaisesRegex(SystemExit, "Unexpected file"):
                scan({path: b""})


if __name__ == "__main__":
    unittest.main()
