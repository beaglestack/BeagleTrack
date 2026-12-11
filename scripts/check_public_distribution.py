#!/usr/bin/env python3
"""Fail publication when catalog payloads are present in public source or a ZIP."""

import argparse
import io
import json
from pathlib import Path, PurePosixPath
import subprocess
import tarfile
import zipfile


ROOT = Path(__file__).resolve().parents[1]
CATALOG_PREFIX = ("platform", "beagletrack", "connectors")


def catalog_path(name):
    parts = PurePosixPath(name.replace("\\", "/").casefold()).parts
    return any(parts[i:i + 3] == CATALOG_PREFIX for i in range(len(parts) - 2))


def connector_data(value):
    if isinstance(value, list):
        return any(connector_data(item) for item in value)
    if not isinstance(value, dict):
        return False
    return {"version", "id", "name", "connector", "url"} <= value.keys() or (
        "presets" in value and connector_data(value["presets"])
    )


def check_entries(entries):
    rejected = 0
    for name, read in entries:
        suffix = PurePosixPath(name).suffix.casefold()
        if catalog_path(name):
            rejected += 1
        elif suffix == ".json":
            try:
                document = json.loads(read())
            except (UnicodeError, json.JSONDecodeError):
                continue
            if connector_data(document):
                rejected += 1
        elif suffix == ".php":
            contents = read()
            if b"Invalid catalog" in contents and b"presets" in contents and b"Catalog unavailable" in contents:
                rejected += 1
    if rejected:
        raise ValueError(f"Catalog-only files in public distribution ({rejected}).")


def check_ref(ref):
    tree = subprocess.check_output(["git", "-C", str(ROOT), "ls-tree", "-r", "--name-only", "-z", ref])
    check_entries(
        (name, lambda path=name: subprocess.check_output(["git", "-C", str(ROOT), "show", f"{ref}:{path}"]))
        for name in tree.decode("utf-8").split("\0") if name
    )


def check_tar(data):
    with tarfile.open(fileobj=io.BytesIO(data)) as archive:
        check_entries(
            (member.name, lambda entry=member: archive.extractfile(entry).read())
            for member in archive if member.isfile()
        )


def check_zip(path):
    if path.name.casefold().endswith("-connectors.zip"):
        raise ValueError("A standalone connector ZIP is forbidden on the public release channel.")
    with zipfile.ZipFile(path) as archive:
        check_entries((name, lambda entry=name: archive.read(entry)) for name in archive.namelist())


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    source = parser.add_mutually_exclusive_group(required=True)
    source.add_argument("--ref")
    source.add_argument("--zip", type=Path, nargs="+")
    args = parser.parse_args()
    try:
        if args.ref:
            revision = subprocess.check_output(
                ["git", "-C", str(ROOT), "rev-parse", "--verify", "--end-of-options", args.ref + "^{commit}"],
                text=True,
            ).strip()
            check_ref(revision)
        else:
            for path in args.zip:
                check_zip(path)
    except ValueError as error:
        parser.exit(1, f"{error}\n")


if __name__ == "__main__":
    main()
