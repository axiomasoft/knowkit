"""Regression tests for worker performance optimizations and exact behavioral parity."""

from __future__ import annotations

from io import BytesIO
from pathlib import Path
from types import SimpleNamespace

import pytest

from knowkit_worker.models import ParsedDocument
from knowkit_worker.ocr import engine as ocr_engine
from knowkit_worker.parsers.pdf import engine as pdf_engine
from knowkit_worker.profiles import DOCLING
from knowkit_worker.protocol import Contracts, Envelope, Refusal, canonical, decode, sha256
from knowkit_worker.rendering import pdf as pdf_render
from knowkit_worker.structure.retention import text_for
from knowkit_worker.structure.tables import Cell, retain_table

ROOT = Path(__file__).resolve().parents[4]
FIXTURES = ROOT / "tests/worker/protocol/fixtures/v1"


def test_retention_text_for_utf8_boundary_o1_matches_prefix_decode():
    text = "alpha é € 😀 ω¹ end"
    raw = text.encode("utf-8")
    ir = {
        "pages": [],
        "segments": [{
            "segmentId": "seg-1",
            "text": text,
            "textDigest": sha256(raw),
        }],
    }

    for lo in range(len(raw)):
        for hi in range(lo + 1, len(raw) + 1):
            span = {
                "kind": "segment",
                "blockId": "b1",
                "segmentId": "seg-1",
                "byteStart": lo,
                "byteEnd": hi,
            }
            try:
                raw[:lo].decode("utf-8")
                expected = raw[lo:hi].decode("utf-8")
            except UnicodeError:
                expected = None

            if expected is None:
                with pytest.raises(Refusal, match="structure_utf8_boundary"):
                    text_for(ir, span, "b1")
            else:
                assert text_for(ir, span, "b1") == expected


def test_canonical_ascii_fast_path_and_utf16_sorting_parity():
    ascii_payload = {"zeta": 1, "alpha": {"b": [1, 2, 3], "a": True}, "mid": "hello"}
    assert canonical(ascii_payload) == b'{"alpha":{"a":true,"b":[1,2,3]},"mid":"hello","zeta":1}'

    # Non-ASCII keys must still sort by UTF-16BE code units (U+10000 precedes U+E000).
    mixed = {"\ue000": 2, "a": 0, "\U00010000": 1, "é": 3}
    assert canonical(mixed) == '{"a":0,"é":3,"\U00010000":1,"\ue000":2}'.encode("utf-8")


def test_contracts_compile_validators_lazily_and_validate_identically():
    contracts = Contracts(ROOT / "schemas")
    assert contracts._validators == {}

    envelope_doc = decode((FIXTURES / "envelope.json").read_bytes())
    contracts.validate(envelope_doc, "job-envelope")
    assert list(contracts._validators) == ["urn:knowkit:schema:job-envelope:1.0"]

    ir_doc = decode((FIXTURES / "ir.json").read_bytes())
    contracts.validate(ir_doc, "document-ir")
    assert set(contracts._validators) == {
        "urn:knowkit:schema:job-envelope:1.0",
        "urn:knowkit:schema:document-ir:1.0",
    }

    bad_version = dict(ir_doc, schemaVersion="ir-9.9")
    with pytest.raises(Refusal, match="unsupported_schema_version"):
        contracts.validate(bad_version, "document-ir")

    bad_ir = dict(ir_doc, unexpectedField=123)
    with pytest.raises(Refusal, match="schema_mismatch"):
        contracts.validate(bad_ir, "document-ir")


def test_envelope_source_digest_cache_avoids_double_hash_and_fails_closed(monkeypatch):
    contracts = Contracts(ROOT / "schemas")
    base = decode((FIXTURES / "envelope.json").read_bytes())
    source = b"%PDF-1.7 sample payload"
    base["inputDigest"] = sha256(source)
    envelope = Envelope.parse(canonical(base), contracts)

    hash_calls = 0
    real_sha256 = __import__("knowkit_worker.protocol", fromlist=["sha256"]).sha256

    def counting_sha256(data: bytes) -> str:
        nonlocal hash_calls
        hash_calls += 1
        return real_sha256(data)

    monkeypatch.setattr("knowkit_worker.protocol.sha256", counting_sha256)

    verified = envelope.verify_source(source)
    assert hash_calls == 1
    # Re-verifying the exact immutable bytes object skips hashing.
    verified.assert_input_digest(source, outcome="denied")
    assert hash_calls == 1

    # Different bytes object (even with tampered content) must hash and fail closed.
    with pytest.raises(Refusal, match="input_digest_mismatch") as exc_info:
        verified.assert_input_digest(b"tampered", outcome="denied")
    assert exc_info.value.outcome == "denied"
    assert hash_calls == 2

    # Mutating expected digest in envelope.value invalidates cache and fails closed.
    verified.value["inputDigest"] = "0" * 64
    with pytest.raises(Refusal, match="input_digest_mismatch"):
        verified.assert_input_digest(source)
    assert hash_calls == 3


def test_parsed_document_ir_bytes_and_envelope_result_compute_digest_flag():
    contracts = Contracts(ROOT / "schemas")
    envelope = Envelope.parse((FIXTURES / "envelope.json").read_bytes(), contracts)
    ir = decode((FIXTURES / "ir.json").read_bytes())
    ir_bytes = canonical(ir)

    assert ParsedDocument(ir) == ParsedDocument(ir, ir_bytes=ir_bytes)

    full = envelope.result(ir, ir_bytes)
    deferred = envelope.result(ir, ir_bytes, compute_digest=False)
    assert "resultDigest" in full
    assert "resultDigest" not in deferred
    assert {k: v for k, v in full.items() if k != "resultDigest"} == deferred


def test_open_pdf_single_pass_scan_eliminates_duplicate_inspect_objects(monkeypatch):
    from PIL import Image
    from reportlab.lib.utils import ImageReader
    from reportlab.pdfgen.canvas import Canvas

    buf = BytesIO()
    canvas = Canvas(buf, pagesize=(200, 200), invariant=1)
    canvas.drawString(10, 180, "Hello single pass")
    canvas.drawImage(ImageReader(Image.new("RGB", (20, 20), "black")), 20, 30, 40, 40)
    canvas.showPage()
    canvas.save()
    source = buf.getvalue()

    inspect_calls = 0
    real_inspect = pdf_render.inspect_objects

    def counting_inspect(page):
        nonlocal inspect_calls
        inspect_calls += 1
        return real_inspect(page)

    monkeypatch.setattr(pdf_render, "inspect_objects", counting_inspect)
    monkeypatch.setattr(pdf_engine, "inspect_objects", counting_inspect)
    monkeypatch.setattr(ocr_engine, "inspect_objects", counting_inspect)

    with pdf_render.open_pdf(source, 10) as document:
        assert inspect_calls == 1
        metadata = pdf_engine.preflight(document)
        # preflight() reuses _knowkit_page_scan without re-running inspect_objects().
        assert inspect_calls == 1
        assert metadata[0]["raster"] is True
        assert metadata[0]["nativeText"] is True
        assert "imageBounds" in metadata[0]

        cached_boxes = ocr_engine._regions_from_bounds(
            metadata[0]["imageBounds"], *metadata[0]["size"], metadata[0]["rotation"]
        )
        page = document[0]
        try:
            direct_boxes = ocr_engine.regions(page)
        finally:
            page.close()
        assert cached_boxes == direct_boxes
        assert inspect_calls == 2  # only from explicit direct regions(page) comparison


def test_map_document_buffers_text_and_populates_ir_bytes():
    class FakeBbox:
        def to_top_left_origin(self, height):
            return self

        def as_tuple(self):
            return (10.0, 10.0, 90.0, 30.0)

    items = [
        SimpleNamespace(
            label="text",
            text=f"Line {i} €",
            prov=[SimpleNamespace(page_no=1, bbox=FakeBbox(), charspan=(0, len(f"Line {i} €")))],
        )
        for i in range(50)
    ]
    native = SimpleNamespace(pages={1: object()}, iterate_items=lambda: [(it, 0) for it in items])
    metadata = [{
        "size": (100.0, 100.0),
        "rotation": 0,
        "objects": True,
        "raster": False,
        "truncated": False,
        "visuals": False,
        "nativeText": True,
        "label": "1",
    }]
    job = {
        "tenantId": "01J00000000000000000000001",
        "sourceVersionId": "01J00000000000000000000002",
        "parserSignature": DOCLING.signature,
        "limits": {"maxAssets": 4, "maxOutputBytes": 262144},
    }

    parsed = pdf_engine.map_document(native, document=None, metadata=metadata, job=job)
    assert parsed.ir_bytes == canonical(parsed.ir)
    raw = parsed.ir["pages"][0]["text"].encode("utf-8")
    assert parsed.ir["pages"][0]["textDigest"] == sha256(raw)
    assert len(parsed.ir["blocks"]) == 50
    for i, block in enumerate(parsed.ir["blocks"]):
        span = block["spans"][0]
        assert raw[span["byteStart"]:span["byteEnd"]].decode("utf-8") == f"Line {i} €"


def test_retain_table_asdict_isolates_input_cell_mutations():
    text = "Header\nValue\n"
    raw = text.encode("utf-8")
    span0 = {"kind": "segment", "blockId": "tbl", "segmentId": "s1", "byteStart": 0, "byteEnd": 6}
    span1 = {"kind": "segment", "blockId": "tbl", "segmentId": "s1", "byteStart": 7, "byteEnd": 12}
    ir = {
        "pages": [],
        "segments": [{"segmentId": "s1", "text": text, "textDigest": sha256(raw)}],
        "blocks": [{
            "blockId": "tbl",
            "kind": "text",
            "origin": "source",
            "spans": [dict(span0), dict(span1)],
            "provenance": {"kind": "verbatim", "supportingRefs": []},
        }],
        "coverage": {"state": "complete", "missingFeatures": [], "diagnostics": []},
    }
    cells = [
        Cell("c0", 0, 0, 1, 1, True, [], None, [], [span0]),
        Cell("c1", 1, 0, 1, 1, False, ["c0"], "kg", [], [span1]),
    ]
    retain_table(ir, "tbl", 2, 1, cells)

    # Mutating original Cell spans/lists must not alter retained IR.
    span0["byteEnd"] = 999
    cells[1].headerRefs.append("tampered")
    stored = ir["blocks"][0]["table"]["cells"]
    assert stored[0]["spans"][0]["byteEnd"] == 6
    assert stored[1]["headerRefs"] == ["c0"]


def test_ocr_buffered_words_and_conservative_output_limit_check(monkeypatch):
    from PIL import Image

    ir = {
        "pages": [{
            "pageId": "page-1",
            "physicalNo": 1,
            "printedLabel": None,
            "text": "",
            "textDigest": sha256(b""),
            "status": "skipped",
        }],
        "blocks": [],
        "coverage": {"diagnostics": []},
    }
    page = ir["pages"][0]
    rows = [
        SimpleNamespace(conf="95.0", left=i * 10, top=0, width=8, height=10, text=f"w{i}é")
        for i in range(10)
    ]
    monkeypatch.setattr(ocr_engine, "recognize", lambda *args, **kwargs: (rows, 0, None))
    img = Image.new("RGB", (200, 100), "white")
    try:
        ocr_engine.process_region(
            ir, page, img, (0.0, 0.0, 100.0, 100.0), (100.0, 100.0),
            None, "eng", 1_000_000, "0" * 64,
        )
    finally:
        img.close()

    raw = page["text"].encode("utf-8")
    assert len(ir["blocks"]) == 10
    for i, block in enumerate(ir["blocks"]):
        span = block["spans"][0]
        assert raw[span["byteStart"]:span["byteEnd"]].decode("utf-8") == f"w{i}é"
