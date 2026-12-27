"""Shared PDF/OCR envelope verification, deterministic block ordering, and coverage counts."""

from __future__ import annotations

from pathlib import Path
from typing import Any, Callable

from ...protocol import Envelope, Refusal, sha256
from .qualification import verify_dependencies, verify_models


def verify_envelope_and_assets(
    source: bytes,
    envelope: Envelope,
    profile: Any,
    model_root: Path,
    *,
    check_dependencies: Callable[[], Any] = verify_dependencies,
    check_models: Callable[[Path], Any] = verify_models,
) -> dict[str, Any]:
    """Validate parser profile, signature, input digest, and local model/dependency pins."""
    job: dict[str, Any] = envelope.value
    if job["parserProfile"] != profile.id or job["parserSignature"] != profile.signature:
        raise Refusal("profile_mismatch")
    if sha256(source) != job["inputDigest"]:
        raise Refusal("input_digest_mismatch", "denied")
    check_dependencies()
    check_models(model_root)
    return job


def order_blocks(blocks: list[dict[str, Any]], assets: list[dict[str, Any]]) -> None:
    """Order blocks deterministically by physical page number and reassign sequential ordinals."""
    asset_pages = {a["assetId"]: int(a["pageId"].removeprefix("page-")) for a in assets}
    blocks.sort(
        key=lambda b: b["spans"][0]["physicalNo"] if b["spans"] else asset_pages[b["assetRefs"][0]]
    )
    for order, block in enumerate(blocks):
        block["order"] = order


def compute_coverage_counts(pages: list[dict[str, Any]]) -> dict[str, int]:
    """Compute canonical IR coverage counts across document pages."""
    return {
        "expected": len(pages),
        "processed": sum(p["status"] in ("ok", "empty") for p in pages),
        "empty": sum(p["status"] == "empty" for p in pages),
        "failed": sum(p["status"] == "failed" for p in pages),
        "skipped": sum(p["status"] == "skipped" for p in pages),
    }
