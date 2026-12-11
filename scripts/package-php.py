#!/usr/bin/env python3
"""Build deterministic BeagleTrack release archives from a Git commit."""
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
    "INSTALL.md", "THIRD_PARTY_NOTICES.md", "CONTRIBUTING.md", "install.sh", "uninstall.sh",
}
PRODUCTION = {
    "app": {".php", ".sql", ".json"},
    "bin": {".php"},
    "public": {".php", ".svg", ".woff2", ".js", ".css", ".txt"},
    "docs": {".md", ".conf", ".png", ".tsv"},
    "assets": {".svg", ".png"},
    "deploy/systemd": {".service", ".timer"},
}
EXCLUDED = {"secret", "secrets", "backup", "backups", "private", "keygen", "bridge", "news-publishing"}
ARCHIVES = {
    "php": "beagletrack-v1.0.5.zip",
    "source": "beagletrack-v1.0.5-source.zip",
    "connectors": "beagletrack-v1.0.5-connectors.zip",
}
CONNECTORS = "platform/beagletrack/connectors/"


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


def archive_path(name, distribution):
    if distribution == "php":
        return "beagletrack/" + name if included(name) else None
    if distribution == "connectors":
        if name == "LICENSE":
            return name
        return name.removeprefix("platform/") if name.startswith(CONNECTORS) else None
    path = PurePosixPath(name)
    if (
        name.startswith("platform/beagletrack/news/")
        or path.stem.casefold() in EXCLUDED
        or any(part.casefold() in EXCLUDED or part == ".git" for part in path.parts)
        or path.suffix.casefold() in {".sqlite", ".sqlite3", ".db", ".key", ".pem", ".log"}
    ):
        raise ValueError(f"Unexpected private source file: {name}")
    return "beagletrack/" + name


def write_entry(target, name, data, mode=0o644):
    entry = zipfile.ZipInfo(name)
    entry.create_system = 3
    entry.external_attr = (0o100000 | (mode & 0o755)) << 16
    # ZIP_STORED yields identical bytes across hosts with different compression libraries.
    target.writestr(entry, data, compress_type=zipfile.ZIP_STORED)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--ref", default="HEAD")
    parser.add_argument("--output", type=Path, default=ROOT / "dist")
    parser.add_argument("--distribution", choices=ARCHIVES, default="php")
    options = parser.parse_args()
    commit = subprocess.check_output(
        ["git", "-C", str(ROOT), "rev-parse", "--verify", "--end-of-options", options.ref + "^{commit}"],
        text=True,
    ).strip()
    source = subprocess.check_output(["git", "-C", str(ROOT), "archive", "--format=tar", commit])
    options.output.mkdir(parents=True, exist_ok=True)
    package = options.output / ARCHIVES[options.distribution]
    with tarfile.open(fileobj=io.BytesIO(source)) as archive, zipfile.ZipFile(package, "w") as target:
        for member in sorted(archive.getmembers(), key=lambda entry: entry.name):
            if member.isdir():
                continue
            name = archive_path(member.name, options.distribution)
            if name is None:
                continue
            if not member.isfile():
                raise ValueError(f"Unexpected special file: {member.name}")
            data = archive.extractfile(member).read()
            write_entry(target, name, data, member.mode)
            if options.distribution == "connectors" and member.name == "LICENSE":
                write_entry(target, "beagletrack/connectors/LICENSE", data, member.mode)
        prefix = "" if options.distribution == "connectors" else "beagletrack/"
        write_entry(target, prefix + "SOURCE-COMMIT.txt", (commit + "\n").encode("ascii"))
    digest = hashlib.sha256(package.read_bytes()).hexdigest()
    package.with_suffix(".zip.sha256").write_text(f"{digest}  {package.name}\n", encoding="ascii", newline="\n")
    print(f"{package} {digest}")


if __name__ == "__main__":
    main()
