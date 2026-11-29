from types import SimpleNamespace
import copy

import pytest

from knowkit_worker.parsers.pdf import engine
from knowkit_worker.protocol import Envelope, Refusal, sha256
from knowkit_worker.rendering.pdf import open_pdf
from knowkit_worker.rendering.phantom_lint import (
    assert_safe_pdf_bytes,
    detect_phantom_text_boxes,
    scan_pdf_active_threats,
)
from knowkit_worker.runtime import docling_resource_caps

from .conftest import CORPUS, job_for


def _minimal_pdf_with_content(content_stream: bytes, extra_catalog: bytes = b"") -> bytes:
    objects = [
        b"1 0 obj\n<< /Type /Catalog /Pages 2 0 R " + extra_catalog + b">>\nendobj\n",
        b"2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n",
        b"3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>\nendobj\n",
        b"4 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n",
        (
            b"5 0 obj\n<< /Length "
            + str(len(content_stream)).encode()
            + b" >>\nstream\n"
            + content_stream
            + b"\nendstream\nendobj\n"
        ),
    ]
    out = bytearray(b"%PDF-1.4\n")
    offsets = [0]
    for obj in objects:
        offsets.append(len(out))
        out.extend(obj)
    xref = len(out)
    out.extend(f"xref\n0 {len(offsets)}\n0000000000 65535 f \n".encode())
    for off in offsets[1:]:
        out.extend(f"{off:010d} 00000 n \n".encode())
    out.extend(f"trailer\n<< /Size {len(offsets)} /Root 1 0 R >>\nstartxref\n{xref}\n%%EOF\n".encode())
    return bytes(out)


def test_phantomlint_blocks_active_pdf_actions_and_obfuscated_names():
    threats = [
        b"/OpenAction << /S /GoTo /D [3 0 R /Fit] >>",
        b"/Open#41ction << /S /Launch /F (cmd) >>",
        b"/AA << /O << /S /Launch >> >>",
        b"/RichMedia 9 0 R",
        b"/EmbeddedFiles 10 0 R",
        b"/J#53 (alert(1))",
    ]
    for extra in threats:
        payload = _minimal_pdf_with_content(b"BT /F1 12 Tf 72 700 Td (safe) Tj ET", extra)
        assert scan_pdf_active_threats(payload), f"Missed threat in {extra!r}"
        with pytest.raises(Refusal, match="active_pdf_denied") as err:
            assert_safe_pdf_bytes(payload)
        assert err.value.outcome == "denied"
        with pytest.raises(Refusal, match="active_pdf_denied"):
            with open_pdf(payload, 5):
                pytest.fail("unsafe PDF accepted")

    # Tokens inside stream...endstream binary payloads do not trigger false positives.
    benign_stream = _minimal_pdf_with_content(b"BT /F1 12 Tf 72 700 Td (/OpenAction /JS safe) Tj ET")
    assert scan_pdf_active_threats(benign_stream) == ()


def test_phantomlint_detects_and_sanitizes_invisible_micro_and_offpage_text():
    stream = (
        b"BT /F1 12 Tf 72 700 Td (Visible Body Text) Tj ET\n"
        b"BT /F1 12 Tf 3 Tr 72 600 Td (Hidden RenderMode3) Tj ET\n"
        b"BT /F1 0.2 Tf 72 500 Td (Tiny Font) Tj ET\n"
        b"BT /F1 12 Tf 900 700 Td (Offpage Injection) Tj ET\n"
    )
    pdf_bytes = _minimal_pdf_with_content(stream)
    with open_pdf(pdf_bytes, 5) as document:
        page = document[0]
        try:
            phantom_boxes = detect_phantom_text_boxes(page, *page.get_size())
            assert len(phantom_boxes) == 3
        finally:
            page.close()
        metadata = engine.preflight(document)
        assert len(metadata[0]["phantomBoxes"]) == 3

        def _bbox(l, b, r, t):
            return SimpleNamespace(to_top_left_origin=lambda h: SimpleNamespace(as_tuple=lambda: (l, h - t, r, h - b)))

        vis_l, vis_b, vis_r, vis_t = 72.0, 695.0, 200.0, 712.0
        inv_l, inv_b, inv_r, inv_t = metadata[0]["phantomBoxes"][0]
        off_l, off_b, off_r, off_t = 900.0, 695.0, 980.0, 712.0

        fake_doc = SimpleNamespace(
            pages={1: SimpleNamespace()},
            iterate_items=lambda: [
                (SimpleNamespace(label="text", text="Visible Body Text", prov=[SimpleNamespace(page_no=1, charspan=(0, 17), bbox=_bbox(vis_l, vis_b, vis_r, vis_t))]), 0),
                (SimpleNamespace(label="text", text="Hidden RenderMode3", prov=[SimpleNamespace(page_no=1, charspan=(0, 18), bbox=_bbox(inv_l, inv_b, inv_r, inv_t))]), 0),
                (SimpleNamespace(label="text", text="Offpage Injection", prov=[SimpleNamespace(page_no=1, charspan=(0, 17), bbox=_bbox(off_l, off_b, off_r, off_t))]), 0),
            ],
        )
        job = job_for(pdf_bytes).value
        parsed = engine.map_document(fake_doc, document, metadata, job)
        assert "Visible Body Text" in parsed.ir["pages"][0]["text"]
        assert "Hidden RenderMode3" not in parsed.ir["pages"][0]["text"]
        assert "Offpage Injection" not in parsed.ir["pages"][0]["text"]
        assert "phantom_text_removed" in parsed.ir["coverage"]["missingFeatures"]
        assert any(d["code"] == "phantom_text_filtered" for d in parsed.ir["coverage"]["diagnostics"])


def test_docling_resource_caps_enforce_page_and_memory_limits(monkeypatch):
    with pytest.raises(Refusal, match="page_limit"):
        with docling_resource_caps(0, 1024):
            pass
    with pytest.raises(Refusal, match="page_limit"):
        with docling_resource_caps(1001, 1024):
            pass

    rss_values = iter([100_000_000, 100_000_000, 300_000_000])
    with monkeypatch.context() as mp:
        mp.setattr("knowkit_worker.runtime.current_rss_bytes", lambda: next(rss_values))
        with pytest.raises(Refusal, match="memory_limit"):
            with docling_resource_caps(10, 50_000_000) as check:
                check()
                check()

    source = (CORPUS / "two-columns.pdf").read_bytes()
    env = job_for(source)
    raw = copy.deepcopy(env.value)
    raw["limits"]["maxPages"] = 1
    capped_env = Envelope(raw)

    monkeypatch.setattr("knowkit_worker.parsers.pdf.engine.verify_dependencies", lambda: None)
    monkeypatch.setattr("knowkit_worker.parsers.pdf.engine.verify_models", lambda _m: None)
    monkeypatch.setattr("knowkit_worker.parsers.pdf.engine.converter", lambda _m, _w: SimpleNamespace(
        convert=lambda *_a, **_kw: SimpleNamespace(document=SimpleNamespace(pages={1: object(), 2: object()}))
    ))
    with pytest.raises(Refusal, match="page_limit"):
        engine.parse(source, capped_env)
