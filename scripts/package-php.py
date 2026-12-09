#!/usr/bin/env python3
"""Build a deterministic native PHP archive from committed production files."""
import argparse
import hashlib
import io
from pathlib import Path, PurePosixPath
import subprocess
import tarfile
import zipfile


ROOT = Path(__file__).resolve().parents[1]
ROOT_FILES = {
    "README.md", "LICENSE", "CHANGELOG.md", "SECURITY.md", "CONFIGURATION.md",
    "INSTALL.md", "THIRD_PARTY_NOTICES.md", "CONTRIBUTING.md", "install.sh",
}
PRODUCTION = {
    "app": {".php", ".sql", ".json"},
    "bin": {".php"},
    "public": {".php", ".svg", ".woff2", ".js", ".css", ".txt"},
    "docs": {".md", ".conf", ".png"},
    "assets": {".svg", ".png"},
    "deploy/systemd": {".service", ".timer"},
}
EXCLUDED = {"secret", "secrets", "backup", "backups", "private", "keygen", "bridge", "news-publishing"}


def included(name):
    path = PurePosixPath(name)
    if any(part.startswith(".") or part.casefold() in EXCLUDED for part in path.parts):
        return False
    if path.stem.casefold() in EXCLUDED:
        return False
    return name in ROOT_FILES or any(
        name.startswith(directory + "/") and path.suffix in suffixes
        for directory, suffixes in PRODUCTION.items()
    )


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--ref", default="HEAD")
    parser.add_argument("--output", type=Path, default=ROOT / "dist")
    options = parser.parse_args()
    commit = subprocess.check_output(
        ["git", "-C", str(ROOT), "rev-parse", "--verify", "--end-of-options", options.ref + "^{commit}"],
        text=True,
    ).strip()
    source = subprocess.check_output(["git", "-C", str(ROOT), "archive", "--format=tar", commit])
    options.output.mkdir(parents=True, exist_ok=True)
    package = options.output / "beagletrack-rc01.zip"
    with tarfile.open(fileobj=io.BytesIO(source)) as archive, zipfile.ZipFile(package, "w") as target:
        for member in sorted(archive.getmembers(), key=lambda entry: entry.name):
            if member.isdir() or not included(member.name):
                continue
            if not member.isfile():
                raise ValueError(f"Unexpected special file: {member.name}")
            entry = zipfile.ZipInfo("beagletrack/" + member.name)
            entry.create_system = 3
            entry.external_attr = (0o100000 | (member.mode & 0o755)) << 16
            # ZIP_STORED yields identical bytes across hosts with different compression libraries.
            target.writestr(entry, archive.extractfile(member).read(), compress_type=zipfile.ZIP_STORED)
    digest = hashlib.sha256(package.read_bytes()).hexdigest()
    package.with_suffix(".zip.sha256").write_text(f"{digest}  {package.name}\n", encoding="ascii", newline="\n")
    print(f"{package} {digest}")


if __name__ == "__main__":
    main()
