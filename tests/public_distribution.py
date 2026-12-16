import hashlib
import io
import json
from pathlib import Path
import sys
import tarfile
import tempfile
import unittest
import zipfile

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "scripts"))
from check_public_distribution import check_entries, check_image, check_release_assets, check_zip


class PublicDistributionTest(unittest.TestCase):
    def test_application_engine_and_translations_are_allowed(self):
        check_entries([
            ("app/connectors/RecipeConnector.php", lambda: b"<?php class RecipeConnector {}"),
            ("app/connectors/CatalogApiConnector.php", lambda: b"<?php class CatalogApiConnector {}"),
            ("app/platform-connectors.php", lambda: b"<?php function platformCatalog() {}"),
            ("app/languages/en.json", lambda: b'{"language":"en","messages":{"connectors":"Connectors"}}'),
        ])

    def test_catalog_paths_are_blocked_even_in_a_wrapped_archive(self):
        for path in ("beagletrack/platform/beagletrack/connectors/icons/demo.png",
                     "platform/beagletrack/connectors/index.php"):
            with self.subTest(path=path), self.assertRaisesRegex(ValueError, "Catalog-only files"):
                check_entries([(path, lambda: b"")])

    def test_renamed_definitions_and_publisher_are_blocked(self):
        definition = {"version": 2, "id": "example", "name": "Example", "connector": "json",
                      "url": "https://example.test"}
        for path, data in (
            ("app/fixtures/example.data", json.dumps(definition).encode()),
            ("public/payload.json", json.dumps({"presets": [definition]}).encode()),
            ("app/other.txt", b"<?php /* Invalid catalog; presets; Catalog unavailable */"),
        ):
            with self.subTest(path=path), self.assertRaisesRegex(ValueError, "Catalog-only files"):
                check_entries([(path, lambda: data)])

    def test_zip_content_and_standalone_package_name_are_blocked(self):
        with tempfile.TemporaryDirectory() as work:
            path = Path(work) / "beagletrack-source.zip"
            with zipfile.ZipFile(path, "w") as archive:
                archive.writestr("platform/beagletrack/connectors/PROVENANCE.tsv", "fixture")
            with self.assertRaisesRegex(ValueError, "Catalog-only files"):
                check_zip(path)
            with self.assertRaisesRegex(ValueError, "standalone connector ZIP"):
                check_zip(Path(work) / "beagletrack-connectors.zip")
            with self.assertRaisesRegex(ValueError, "private catalog ZIP"):
                check_zip(Path(work) / "beagletrack-catalog-standalone-private.zip")

    def test_standalone_publisher_and_build_template_are_blocked(self):
        stub = b"header('Content-Type: application/json'); /* decodeTrackerPreset( Catalog unavailable $manifest $presets */"
        for contents in (stub, b"<?php " + stub):
            with self.assertRaisesRegex(ValueError, "Catalog-only files"):
                check_entries([("public/renamed.data", lambda: contents)])

    def test_v4_nested_definitions_and_new_publisher_are_blocked(self):
        recipe = {"version": 4, "identity": {"origin": "https://tracker.example.net"}, "authentication": {},
                  "retrieval": [], "mapping": {}}
        check_entries([("tests/fixtures/example.json", lambda: json.dumps(recipe).encode())])
        for data in (json.dumps(recipe).encode(), json.dumps({"recipe": recipe}).encode(),
                     b"<?php /* BEAGLETRACK_CATALOG_RUNTIME; presets; Catalog unavailable */"):
            with self.assertRaisesRegex(ValueError, "Catalog-only files"):
                check_entries([("app/payload.dat", lambda: data)])

    def test_synthetic_fixture_allowance_does_not_cover_live_hosts(self):
        fixture = {"version": 2, "id": "test", "name": "Fixture", "connector": "json",
                   "url": "https://tracker.example.test", "recipe": {"origin": "https://api.example.net"}}
        path = "beagletrack/tests/fixtures/tracker.data"
        check_entries([(path, lambda: json.dumps(fixture).encode())])
        fixture["recipe"]["origin"] = "https://tracker.beaglestack.com"
        with self.assertRaisesRegex(ValueError, "Catalog-only files"):
            check_entries([(path, lambda: json.dumps(fixture).encode())])

    def test_all_image_layers_are_scanned(self):
        def layer(path):
            output = io.BytesIO()
            with tarfile.open(fileobj=output, mode="w:gz") as archive:
                body = b"fixture"
                member = tarfile.TarInfo(path)
                member.size = len(body)
                archive.addfile(member, io.BytesIO(body))
            return output.getvalue()

        with tempfile.TemporaryDirectory() as work:
            path = Path(work) / "image.tar"
            for catalog_in_lower_layer in (False, True):
                first = "platform/beagletrack/connectors/example.json" if catalog_in_lower_layer else "app/engine.php"
                with tarfile.open(path, "w") as archive:
                    for name, body in (
                        ("manifest.json", b'[{"Layers":["lower","upper"]}]'),
                        ("lower", layer(first)),
                        ("upper", layer("platform/beagletrack/.wh.connectors")),
                    ):
                        member = tarfile.TarInfo(name)
                        member.size = len(body)
                        archive.addfile(member, io.BytesIO(body))
                if catalog_in_lower_layer:
                    with self.assertRaisesRegex(ValueError, "Catalog-only files"):
                        check_image(path)
                else:
                    check_image(path)

    def test_release_attachment_names_are_allowlisted(self):
        check_release_assets("v1.2.3", ["beagletrack-v1.2.3.zip", "runtime-source-index.tsv"])
        for name in ("beagletrack-v1.2.3-connectors.zip", "renamed-download.zip", "beagletrack-v1.2.3.zip.sha256.bak"):
            with self.subTest(name=name), self.assertRaisesRegex(ValueError, "unexpected attachment"):
                check_release_assets("v1.2.3", [name])

    def test_multi_platform_oci_archive_checks_every_manifest(self):
        blobs = {}

        def descriptor(media, payload):
            if not isinstance(payload, bytes):
                payload = json.dumps(payload).encode()
            digest = hashlib.sha256(payload).hexdigest()
            blobs["blobs/sha256/" + digest] = payload
            return {"mediaType": "application/vnd.oci." + media, "digest": "sha256:" + digest}

        def manifest(path, body):
            output = io.BytesIO()
            with tarfile.open(fileobj=output, mode="w:gz") as archive:
                member = tarfile.TarInfo(path)
                member.size = len(body)
                archive.addfile(member, io.BytesIO(body))
            return descriptor("image.manifest.v1+json",
                              {"layers": [descriptor("image.layer.v1.tar+gzip", output.getvalue())]})

        clean = manifest("app/connectors/RecipeConnector.php", b"<?php class RecipeConnector {}")
        blocked = manifest("app/payload.dat", b'{"version":2,"id":"example","name":"Example","connector":"json","url":"https://example.test"}')
        with tempfile.TemporaryDirectory() as work:
            path = Path(work) / "oci.tar"
            for manifests in ([clean], [clean, blocked]):
                root = {"manifests": [descriptor("image.index.v1+json", {"manifests": manifests})]}
                with tarfile.open(path, "w") as archive:
                    for name, body in {"index.json": json.dumps(root).encode(), **blobs}.items():
                        member = tarfile.TarInfo(name)
                        member.size = len(body)
                        archive.addfile(member, io.BytesIO(body))
                if blocked in manifests:
                    with self.assertRaisesRegex(ValueError, "Catalog-only files"):
                        check_image(path)
                else:
                    check_image(path)


if __name__ == "__main__":
    unittest.main()
