import json
from pathlib import Path
import sys
import tempfile
import unittest
import zipfile

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "scripts"))
from check_public_distribution import check_entries, check_zip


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
            ("app/fixtures/example.json", json.dumps(definition).encode()),
            ("public/payload.json", json.dumps({"presets": [definition]}).encode()),
            ("app/other.php", b"<?php /* Invalid catalog; presets; Catalog unavailable */"),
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


if __name__ == "__main__":
    unittest.main()
