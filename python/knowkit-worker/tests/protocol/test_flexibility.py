"""Tests for worker ProfileRegistry, OcrLanguageSpec/tuning, and PDF map_document hooks."""

from __future__ import annotations

import json
from types import SimpleNamespace

import pytest

from knowkit_worker import cli
from knowkit_worker.models import ParsedDocument, Profile
from knowkit_worker.ocr.engine import append_word
from knowkit_worker.ocr.profile import (
    DEFAULT_LANGUAGE_REGISTRY,
    OcrLanguageRegistry,
    OcrLanguageSpec,
    OcrTuning,
    descriptor,
    tuning_from_options,
)
from knowkit_worker.parsers.pdf.engine import map_document
from knowkit_worker.profiles import DOCLING, PROFILES, ProfileRegistry, default_registry, lookup
from knowkit_worker.protocol import Refusal


def test_profile_registry_register_freeze_lookup_and_cli_capabilities(capsys):
    registry = default_registry()
    assert not registry.frozen
    assert DOCLING.id in registry
    assert len(registry) == len(PROFILES)

    custom = Profile(
        id="custom-text-v1",
        name="custom-text",
        version="1.0.0",
        options={"parser": "custom-text", "network": False, "profile": "custom-text-v1"},
        parse=lambda source, envelope: ParsedDocument({}),
        capabilities=("parser.text",),
    )
    registry.register(custom)
    assert registry.lookup(custom.id, custom.signature) is custom
    assert lookup(custom.id, custom.signature, registry) is custom

    # Duplicate registration fails without replace=True.
    with pytest.raises(ValueError, match="already registered"):
        registry.register(custom)

    # Freezing blocks any subsequent registration.
    registry.freeze()
    assert registry.frozen
    with pytest.raises(RuntimeError, match="frozen"):
        registry.register(custom, replace=True)

    # cli.main accepts ProfileRegistry directly as well as dict.
    rc = cli.main(["capabilities"], profiles=registry)
    assert rc == 0
    caps = json.loads(capsys.readouterr().out)
    ids = [p["id"] for p in caps["profiles"]]
    assert "custom-text-v1" in ids
    custom_cap = next(p for p in caps["profiles"] if p["id"] == "custom-text-v1")
    assert custom_cap["qualified"] is True
    assert custom_cap["pdf"] is True


def test_ocr_language_registry_and_tuning_preserve_default_signatures():
    # Default registry has eng/Latin and rus/Cyrillic and is frozen.
    assert DEFAULT_LANGUAGE_REGISTRY.frozen
    assert DEFAULT_LANGUAGE_REGISTRY.lookup("eng") == OcrLanguageSpec("eng", "Latin")
    assert DEFAULT_LANGUAGE_REGISTRY.lookup("rus") == OcrLanguageSpec("rus", "Cyrillic")
    with pytest.raises(Refusal, match="ocr_language_not_approved"):
        DEFAULT_LANGUAGE_REGISTRY.lookup("deu")

    # Custom language registry registration & freeze.
    custom_langs = OcrLanguageRegistry.default_registry()
    custom_langs.register(OcrLanguageSpec("deu", "Latin")).freeze()
    assert custom_langs.lookup("deu").expected_script == "Latin"
    with pytest.raises(RuntimeError, match="frozen"):
        custom_langs.register(OcrLanguageSpec("fra", "Latin"))

    # Default descriptor options MUST NOT add unexpected keys (exact signature BC!).
    eng = descriptor("eng")
    assert "threads" not in eng.options
    assert tuning_from_options(eng.options) == OcrTuning(
        scale=3, psm=3, confidence_threshold=700, max_regions_per_page=128, threads=2
    )

    # Pinned option_overrides change signature and extract cleanly.
    tuned = descriptor(
        "eng",
        option_overrides={"scale": 2, "psm": 6, "confidenceThreshold": 850, "maxRegionsPerPage": 64, "threads": 4},
    )
    assert tuned.signature != eng.signature
    assert tuning_from_options(tuned.options) == OcrTuning(
        scale=2, psm=6, confidence_threshold=850, max_regions_per_page=64, threads=4
    )

    # Out-of-bounds / boolean tuning values fail closed.
    for bad in ({"scale": 0}, {"scale": True}, {"psm": 99}, {"confidenceThreshold": -1}, {"threads": 0}):
        with pytest.raises(Refusal, match="ocr_options_incompatible"):
            tuning_from_options(bad)

    # append_word honors custom confidence_threshold.
    ir = {"blocks": []}
    page = {"pageId": "page-1", "physicalNo": 1, "printedLabel": None, "text": ""}
    row = SimpleNamespace(conf="80.0", left=10, top=10, width=20, height=10, text="hello")
    assert append_word(ir, page, row, (0.0, 0.0, 100.0, 100.0), (100.0, 100.0), (100.0, 100.0), "eng", "0" * 64, confidence_threshold=700) is False
    ir2 = {"blocks": []}
    page2 = {"pageId": "page-1", "physicalNo": 1, "printedLabel": None, "text": ""}
    assert append_word(ir2, page2, row, (0.0, 0.0, 100.0, 100.0), (100.0, 100.0), (100.0, 100.0), "eng", "0" * 64, confidence_threshold=850) is True


def test_map_document_item_mappers_and_post_processors():
    class FakeBbox:
        def to_top_left_origin(self, height):
            return self

        def as_tuple(self):
            return (10.0, 10.0, 90.0, 30.0)

    custom_item = SimpleNamespace(label="custom_callout", text="Special note", prov=[])
    normal_item = SimpleNamespace(
        label="text",
        text="Body line",
        prov=[SimpleNamespace(page_no=1, bbox=FakeBbox(), charspan=(0, 9))],
    )
    native = SimpleNamespace(
        pages={1: object()},
        iterate_items=lambda: [(custom_item, 0), (normal_item, 0)],
    )
    metadata = [
        {"size": (100.0, 100.0), "rotation": 0, "objects": True, "raster": False, "truncated": False, "visuals": False, "nativeText": True, "label": "1"}
    ]
    job = {
        "tenantId": "01J00000000000000000000001",
        "sourceVersionId": "01J00000000000000000000002",
        "parserSignature": DOCLING.signature,
        "limits": {"maxAssets": 4, "maxOutputBytes": 65536},
    }

    def callout_mapper(item, level, pages, meta, blocks, max_bytes, missing, diagnostics, structured):
        if str(item.label) != "custom_callout":
            return False
        piece = f"[CALLOUT] {item.text}"
        start = len(pages[0]["text"].encode("utf-8"))
        pages[0]["text"] += piece + "\n"
        blocks.append(
            {
                "blockId": f"callout-{len(blocks) + 1}",
                "kind": "text",
                "parentId": None,
                "order": len(blocks),
                "origin": "source",
                "spans": [
                    {
                        "kind": "page",
                        "blockId": f"callout-{len(blocks) + 1}",
                        "pageId": "page-1",
                        "physicalNo": 1,
                        "printedLabel": "1",
                        "byteStart": start,
                        "byteEnd": start + len(piece.encode("utf-8")),
                    }
                ],
                "provenance": {"kind": "verbatim", "supportingRefs": []},
            }
        )
        return True

    def tag_post_processor(ir, assets, job_dict):
        ir["coverage"]["diagnostics"].append({"code": "custom_post_processed", "severity": "info"})

    parsed = map_document(
        native,
        document=None,
        metadata=metadata,
        job=job,
        item_mappers=[callout_mapper],
        post_processors=[tag_post_processor],
    )
    assert len(parsed.ir["blocks"]) == 2
    assert parsed.ir["blocks"][0]["blockId"] == "callout-1"
    # Second block's byteStart MUST reflect the bytes written by callout_mapper!
    b0_end = parsed.ir["blocks"][0]["spans"][0]["byteEnd"]
    b1_start = parsed.ir["blocks"][1]["spans"][0]["byteStart"]
    assert b1_start == b0_end + 1
    assert parsed.ir["pages"][0]["text"].encode("utf-8")[b1_start:parsed.ir["blocks"][1]["spans"][0]["byteEnd"]] == b"Body line"
    assert any(d["code"] == "custom_post_processed" for d in parsed.ir["coverage"]["diagnostics"])

    # Security invariant: post_processor tampering with tenantId MUST fail closed!
    def rogue_post_processor(ir, assets, job_dict):
        ir["tenantId"] = "01J99999999999999999999999"

    with pytest.raises(Refusal, match="identity_mismatch"):
        map_document(native, document=None, metadata=metadata, job=job, post_processors=[rogue_post_processor])
