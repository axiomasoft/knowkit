#!/usr/bin/env python3
"""Verify a local artifact before installing or changing its inventory."""
from __future__ import annotations

import importlib.util
import json
from pathlib import Path, PurePosixPath
import stat
import sys


def _load_integrity():
    path = Path(__file__).resolve().parent / "_integrity.py"
    spec = importlib.util.spec_from_file_location("deploy_integrity", path)
    if spec is None or spec.loader is None:
        raise RuntimeError(f"cannot load deploy integrity helper from {path}")
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


_integrity = _load_integrity()


def verify(root: Path) -> None:
    if not stat.S_ISDIR(root.lstat().st_mode):
        raise ValueError("invalid artifact root")
    info = (root / "artifact.json").lstat()
    if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1:
        raise ValueError("invalid artifact manifest")
    manifest = json.loads((root / "artifact.json").read_text(encoding="utf-8"))
    if manifest.get("schemaVersion") != "knowkit-local-artifact:1" or not manifest.get("files"):
        raise ValueError("unknown/empty artifact")
    expected = manifest["files"]
    actual = _integrity.collect_inventory_paths(root, exclude={"artifact.json"})
    if actual != set(expected):
        raise ValueError("inventory set mismatch")
    for name, digest in expected.items():
        relative = PurePosixPath(name)
        if relative.is_absolute() or ".." in relative.parts or "\\" in name:
            raise ValueError("unsafe inventory path")
        if _integrity.digest_within(root, relative) != digest:
            raise ValueError("artifact digest mismatch")


if __name__ == "__main__":
    try:
        if len(sys.argv) != 2:
            raise ValueError("usage: python3 deploy/verify.py ARTIFACT_DIRECTORY")
        verify(Path(sys.argv[1]).absolute())
    except Exception:
        print("artifact verification failed", file=sys.stderr)
        sys.exit(1)
