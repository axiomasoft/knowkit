#!/usr/bin/env python3
"""Extend the qualified PDF sandbox image with a verified offline OCR inventory."""

from __future__ import annotations

import argparse
import importlib.util
import json
from pathlib import Path
import shutil
from types import ModuleType

from knowkit_worker.ocr.qualification import record, verify_native


def _load_module(name: str, path: Path) -> ModuleType:
    spec = importlib.util.spec_from_file_location(name, path)
    if spec is None or spec.loader is None:
        raise RuntimeError(f"cannot load module {name!r} from {path}")
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


def build(destination: Path, models: Path, native: Path) -> None:
    verify_native(native)
    worker = Path(__file__).parent
    repo = worker.parents[1]
    pdf = _load_module("pdf_runtime_build", worker / "build_pdf_runtime.py")
    pdf.build(destination, models, write_manifest=False)
    site = destination / "runtime/lib/python3.12/site-packages"
    shutil.copytree(native, site / "knowkit_worker/ocr/native")
    sbom_path = destination / "sbom.json"
    sbom = json.loads(sbom_path.read_text())
    sbom["schemaVersion"] = "knowkit-ocr-sbom-1.0"
    sbom["ocr"] = record()
    sbom_path.write_text(json.dumps(sbom, sort_keys=True, indent=2) + "\n")
    base = _load_module("worker_runtime_build", repo / "deploy/worker/build_runtime.py")
    base.write_bom(
        destination,
        repo,
        models=pdf.record()["modelAssets"] + record()["modelAssets"],
        qualified_parser_profiles=["docling-pdf-text-v1", *record()["enabledProfiles"]],
    )


if __name__ == "__main__":
    parser = argparse.ArgumentParser(__doc__)
    parser.add_argument("--destination", required=True, type=Path)
    parser.add_argument("--model-root", required=True, type=Path)
    parser.add_argument("--native-root", required=True, type=Path)
    args = parser.parse_args()
    build(args.destination, args.model_root, args.native_root)
