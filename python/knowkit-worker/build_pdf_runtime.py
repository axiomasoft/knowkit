#!/usr/bin/env python3
"""Explicit controlled build; model downloads never occur in the worker.

First sync uv.lock. Run --fetch-models --model-root <private-directory> once,
then --model-root <same-directory> --destination <new-runtime-root> offline.
The output extends P6.1's sandbox runtime; models and notices enter its BOM.
"""

from __future__ import annotations

import argparse
import importlib.util
import json
from pathlib import Path
import shutil
from types import ModuleType
import urllib.parse
import urllib.request

from knowkit_worker.parsers.pdf.qualification import record, verify_dependencies, verify_models
from knowkit_worker.protocol import sha256


def _load_module(name: str, path: Path) -> ModuleType:
    spec = importlib.util.spec_from_file_location(name, path)
    if spec is None or spec.loader is None:
        raise RuntimeError(f"cannot load module {name!r} from {path}")
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


class _HttpsOnlyRedirectHandler(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        if urllib.parse.urlsplit(newurl).scheme != "https":
            raise RuntimeError("model download redirect must use https")
        return super().redirect_request(req, fp, code, msg, headers, newurl)


def fetch(root: Path) -> None:
    root.mkdir(parents=True, exist_ok=True)
    opener = urllib.request.build_opener(_HttpsOnlyRedirectHandler)
    for asset in record()["modelAssets"]:
        path = root / asset["path"]
        path.parent.mkdir(parents=True, exist_ok=True)
        if path.exists() and sha256(path.read_bytes()) == asset["sha256"]:
            continue
        url = asset["source"]
        if urllib.parse.urlsplit(url).scheme != "https":
            raise RuntimeError("model download URL must use https")
        with opener.open(url, timeout=60) as source:
            data = source.read(asset["byteLength"] + 1)
        if len(data) != asset["byteLength"] or sha256(data) != asset["sha256"]:
            raise RuntimeError("model download digest mismatch")
        path.write_bytes(data)
    verify_models(root)


def build(root: Path, models: Path, *, write_manifest: bool = True) -> None:
    verify_dependencies()
    verify_models(models)
    repo = Path(__file__).resolve().parents[2]
    base = _load_module("base_worker_build", repo / "deploy/worker/build_runtime.py")
    base.build(root, repo, write_manifest=False)
    site = root / "runtime/lib/python3.12/site-packages"
    target = site / "knowkit_worker/parsers/pdf/models"
    shutil.copytree(models, target)
    shutil.copytree(Path(__file__).parent / "third_party", root / "runtime/third_party")
    (root / "sbom.json").write_text(json.dumps({
        "schemaVersion": "knowkit-pdf-sbom-1.0",
        "lockDigest": record()["lockDigest"],
        "components": record()["transitiveComponents"],
        "modelAssets": record()["modelAssets"],
    }, sort_keys=True, indent=2) + "\n")
    if write_manifest:
        base.write_bom(
            root,
            repo,
            models=record()["modelAssets"],
            qualified_parser_profiles=["docling-pdf-text-v1"],
        )


if __name__ == "__main__":
    parser = argparse.ArgumentParser(__doc__)
    parser.add_argument("--model-root", required=True, type=Path)
    parser.add_argument("--fetch-models", action="store_true")
    parser.add_argument("--destination", type=Path)
    args = parser.parse_args()
    if args.fetch_models:
        fetch(args.model_root)
    if args.destination:
        build(args.destination, args.model_root)
    if not args.fetch_models and not args.destination:
        parser.error("choose --fetch-models or --destination")
