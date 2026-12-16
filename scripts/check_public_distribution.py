#!/usr/bin/env python3
"""Fail publication when catalog payloads are present in public distributions."""

import argparse
import io
import json
from pathlib import Path, PurePosixPath
import re
import subprocess
import sys
import tarfile
from urllib.parse import urlsplit
import zipfile


ROOT = Path(__file__).resolve().parents[1]
CATALOG_PREFIX = ("platform", "beagletrack", "connectors")
SCAN_BYTES = 256 * 1024


def catalog_path(name):
    parts = PurePosixPath(name.replace("\\", "/").casefold()).parts
    return any(parts[i:i + 3] == CATALOG_PREFIX for i in range(len(parts) - 2))


def connector_data(value):
    if isinstance(value, list):
        return any(connector_data(item) for item in value)
    if not isinstance(value, dict):
        return False
    return {"version", "id", "name", "connector", "url"} <= value.keys() or (
        value.get("version") == 4 and {"identity", "authentication", "retrieval", "mapping"} <= value.keys()
    ) or any(
        connector_data(value[key]) for key in ("presets", "recipe", "workspace", "definition", "recipe_v4")
        if key in value
    )


def synthetic_fixture(name, value):
    parts = PurePosixPath(name.replace("\\", "/").casefold()).parts
    if not any(parts[i:i + 2] == ("tests", "fixtures") for i in range(len(parts) - 1)):
        return False

    def strings(data):
        if isinstance(data, dict):
            for item in data.values():
                yield from strings(item)
        elif isinstance(data, list):
            for item in data:
                yield from strings(item)
        elif isinstance(data, str):
            yield data

    try:
        hosts = [urlsplit(item).hostname for item in strings(value) if item.lower().startswith(("http://", "https://"))]
    except ValueError:
        return False
    reserved = (".test", ".example", ".invalid", ".example.com", ".example.net", ".example.org")
    return bool(hosts) and all(
        host and (host.endswith(reserved) or host in {"example.com", "example.net", "example.org"})
        for host in hosts
    )


def catalog_publisher(contents):
    standalone_signature = (
        b"decodeTrackerPreset(", b"Catalog unavailable", b"$manifest", b"$presets",
    )
    return (
        contents.startswith((b"<?php", b"header("))
        and all(marker in contents for marker in standalone_signature)
    ) or (
        contents.startswith(b"<?php")
        and b"presets" in contents and b"Catalog unavailable" in contents
        and (b"Invalid catalog" in contents or b"BEAGLETRACK_CATALOG_RUNTIME" in contents)
    )


def check_entries(entries):
    rejected = 0
    for name, read in entries:
        if catalog_path(name):
            rejected += 1
            continue
        contents = read().removeprefix(b"\xef\xbb\xbf").lstrip()
        if contents.startswith((b"{", b"[")):
            try:
                document = json.loads(contents)
            except (UnicodeError, json.JSONDecodeError):
                continue
            if connector_data(document) and not synthetic_fixture(name, document):
                rejected += 1
        elif catalog_publisher(contents):
            rejected += 1
    if rejected:
        raise ValueError(f"Catalog-only files in public distribution ({rejected}).")


def check_ref(ref):
    tree = subprocess.check_output(["git", "-C", str(ROOT), "ls-tree", "-r", "--name-only", "-z", ref])
    check_entries(
        (name, lambda path=name: subprocess.check_output(["git", "-C", str(ROOT), "show", f"{ref}:{path}"]))
        for name in tree.decode("utf-8").split("\0") if name
    )


def scan_tar(archive):
    check_entries(
        (member.name, lambda entry=member: archive.extractfile(entry).read(SCAN_BYTES))
        for member in archive if member.isfile()
    )


def check_tar(data):
    with tarfile.open(fileobj=io.BytesIO(data)) as archive:
        scan_tar(archive)


def check_zip(path):
    if path.name.casefold().endswith(("-connectors.zip", "-catalog-standalone-private.zip")):
        raise ValueError("A standalone connector ZIP or private catalog ZIP is forbidden on the public release channel.")
    with zipfile.ZipFile(path) as archive:
        def prefix(name):
            with archive.open(name) as entry:
                return entry.read(SCAN_BYTES)

        check_entries((name, lambda entry=name: prefix(entry)) for name in archive.namelist())


def check_image(path):
    with tarfile.open(path) as archive:
        if "manifest.json" in archive.getnames():
            images = json.load(archive.extractfile("manifest.json"))
            layers = {layer for image in images for layer in image["Layers"]}
        else:
            layers = set()

            def walk(descriptors):
                for descriptor in descriptors:
                    digest = descriptor["digest"]
                    if not re.fullmatch(r"sha256:[0-9a-f]{64}", digest):
                        raise ValueError("Invalid OCI descriptor digest.")
                    blob = "blobs/sha256/" + digest.split(":")[1]
                    kind = descriptor["mediaType"]
                    if kind.endswith((".index.v1+json", ".manifest.list.v2+json")):
                        walk(json.load(archive.extractfile(blob))["manifests"])
                    elif kind.endswith((".manifest.v1+json", ".manifest.v2+json")):
                        manifest = json.load(archive.extractfile(blob))
                        walk(manifest["layers"])
                    elif ".tar" in kind:
                        layers.add(blob)
                    elif not kind.startswith("application/vnd.in-toto"):
                        raise ValueError(f"Unsupported OCI layer format: {kind}")

            walk(json.load(archive.extractfile("index.json"))["manifests"])
        if not layers:
            raise ValueError("Image archive has no inspectable filesystem layers.")
        for layer in sorted(layers):
            with tarfile.open(fileobj=archive.extractfile(layer), mode="r|*") as contents:
                scan_tar(contents)


def check_release_assets(tag, assets):
    if not re.fullmatch(r"v[0-9]+\.[0-9]+\.[0-9]+", tag):
        raise ValueError("Expected a stable version tag.")
    base = f"beagletrack-{tag}"
    allowed = {base + suffix for suffix in (".zip", ".zip.sha256", "-source.zip", "-source.zip.sha256")}
    allowed |= {"runtime-source-index.tsv", "SHA256SUMS"}
    if any(asset not in allowed for asset in assets):
        raise ValueError("The GitHub release includes an unexpected attachment.")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    source = parser.add_mutually_exclusive_group(required=True)
    source.add_argument("--ref")
    source.add_argument("--zip", type=Path, nargs="+")
    source.add_argument("--context-tar", type=Path)
    source.add_argument("--image", type=Path, nargs="+")
    source.add_argument("--release-assets", metavar="TAG")
    args = parser.parse_args()
    try:
        if args.ref:
            revision = subprocess.check_output(
                ["git", "-C", str(ROOT), "rev-parse", "--verify", "--end-of-options", args.ref + "^{commit}"],
                text=True,
            ).strip()
            check_ref(revision)
        elif args.zip:
            for path in args.zip:
                check_zip(path)
        elif args.context_tar:
            with tarfile.open(args.context_tar) as archive:
                scan_tar(archive)
        elif args.image:
            for path in args.image:
                check_image(path)
        else:
            check_release_assets(args.release_assets, json.load(sys.stdin))
    except ValueError as error:
        parser.exit(1, f"{error}\n")


if __name__ == "__main__":
    main()
