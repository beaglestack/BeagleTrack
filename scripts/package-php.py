#!/usr/bin/env python3
"""Build deterministic BeagleTrack release archives from a Git commit."""
import argparse
import hashlib
import io
from pathlib import Path, PurePosixPath
import re
import subprocess
import tarfile
import zipfile

from check_public_distribution import check_ref, check_tar, check_zip


ROOT = Path(__file__).resolve().parents[1]
ROOT_FILES = {
    "README.md", "LICENSE", "CHANGELOG.md", "SECURITY.md", "CONFIGURATION.md",
    "INSTALL.md", "THIRD_PARTY_NOTICES.md", "CONTRIBUTING.md", "install.sh", "uninstall.sh",
    "RECIPE_V4_SPECIFICATION.md", "BCL_INTEGRATION_GUIDE.md", "BEAGLETRACK_1.5_RELEASE_REPORT.md",
    "BEAGLETRACK_1.5.1_RELEASE_REPORT.md",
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
SUFFIXES = {"php": ".zip", "source": "-source.zip"}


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
    parser.add_argument("--distribution", choices=SUFFIXES, default="php")
    options = parser.parse_args()
    commit = subprocess.check_output(
        ["git", "-C", str(ROOT), "rev-parse", "--verify", "--end-of-options", options.ref + "^{commit}"],
        text=True,
    ).strip()
    source = subprocess.check_output(["git", "-C", str(ROOT), "archive", "--format=tar", commit])
    try:
        check_ref(commit)
        check_tar(source)
    except ValueError as error:
        parser.exit(1, f"{error}\n")
    bootstrap = subprocess.check_output(["git", "-C", str(ROOT), "show", f"{commit}:app/bootstrap.php"], text=True)
    declared = re.search(r"^const BEAGLETRACK_VERSION = '(v[0-9]+\.[0-9]+\.[0-9]+)';$", bootstrap, re.MULTILINE)
    if not declared:
        parser.exit(1, "The release ref must declare a stable application version.\n")
    if options.ref.startswith("refs/tags/") and declared.group(1) != options.ref.removeprefix("refs/tags/"):
        parser.exit(1, "The stable tag and application version differ.\n")
    options.output.mkdir(parents=True, exist_ok=True)
    package = options.output / f"beagletrack-{declared.group(1)}{SUFFIXES[options.distribution]}"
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
        write_entry(target, "beagletrack/SOURCE-COMMIT.txt", (commit + "\n").encode("ascii"))
    check_zip(package)
    digest = hashlib.sha256(package.read_bytes()).hexdigest()
    package.with_suffix(".zip.sha256").write_text(f"{digest}  {package.name}\n", encoding="ascii", newline="\n")
    print(f"{package} {digest}")


if __name__ == "__main__":
    main()
