"""Native Docling IR mapping, not the donor's Markdown export.

Adapts DeepTutor Docling readiness/options (Apache-2.0, revision
f7aed0744c36c5afef16a4261c31ebee1208cac2). Its catch-and-default converter
fallback is deliberately rejected: unsupported effective settings are incompatible.
"""

from __future__ import annotations

from collections.abc import Callable, Sequence
from contextlib import redirect_stderr, redirect_stdout
from io import BytesIO
import os
from pathlib import Path
from typing import Any

from ...models import Asset, ParsedDocument
from ...protocol import Envelope, Refusal, canonical, sha256
from ...rendering.pdf import bbox, inspect_objects, open_pdf, page_png
from ...runtime import offline_environment
from ...structure.docling import map_table
from ...structure.formulas import retain_formula
from .ir_finalize import compute_coverage_counts, order_blocks, verify_envelope_and_assets
from .qualification import ROOT, verify_dependencies, verify_models

MODEL_REVISION = "8f39ad3c0b4c58e9c2d2c84a38465abf757272d8"

ItemMapper = Callable[
    [
        Any,
        int,
        list[dict[str, Any]],
        list[dict[str, Any]],
        list[dict[str, Any]],
        int,
        set[str],
        list[dict[str, Any]],
        bool,
    ],
    bool,
]

PostProcessor = Callable[[dict[str, Any], list[Asset], dict[str, Any]], None]


def converter(model_root: Path, wall_seconds: int) -> Any:
    from docling.backend.pypdfium2_backend import PyPdfiumDocumentBackend
    from docling.datamodel.accelerator_options import AcceleratorDevice, AcceleratorOptions
    from docling.datamodel.base_models import InputFormat
    from docling.datamodel.pipeline_options import LayoutObjectDetectionOptions, PdfPipelineOptions
    from docling.document_converter import DocumentConverter, PdfFormatOption

    layout = LayoutObjectDetectionOptions.from_preset("layout_heron_default")
    layout.model_spec.revision = MODEL_REVISION
    layout.model_spec.engine_overrides = {}
    layout.keep_empty_clusters = True
    expected_layout = layout.model_dump(mode="json")
    options = PdfPipelineOptions(
        artifacts_path=model_root, do_ocr=False, do_table_structure=False,
        do_code_enrichment=False, do_formula_enrichment=False,
        do_picture_classification=False, do_picture_description=False,
        enable_remote_services=False, allow_external_plugins=False,
        force_backend_text=False, generate_page_images=False, generate_picture_images=False,
        images_scale=1, layout_options=layout, document_timeout=wall_seconds,
        accelerator_options=AcceleratorOptions(device=AcceleratorDevice.CPU, num_threads=2),
    )
    effective = options.model_dump(mode="json", serialize_as_any=True)
    required = dict(do_ocr=False, do_table_structure=False, do_code_enrichment=False,
                    do_formula_enrichment=False, do_picture_description=False,
                    do_picture_classification=False, enable_remote_services=False,
                    allow_external_plugins=False, force_backend_text=False,
                    generate_page_images=False, generate_picture_images=False, images_scale=1)
    if (any(effective.get(k) != v for k, v in required.items())
            or options.layout_options.model_dump(mode="json") != expected_layout):
        raise Refusal("effective_profile_mismatch")
    return DocumentConverter(allowed_formats=[InputFormat.PDF], format_options={
        InputFormat.PDF: PdfFormatOption(pipeline_options=options, backend=PyPdfiumDocumentBackend),
    })


def diagnostic(code: str, severity: str = "warning") -> dict[str, Any]:
    return {"code": code, "severity": severity}


def preflight(document: Any) -> list[dict[str, Any]]:
    import pypdfium2 as pdfium

    cached_scans = getattr(document, "_knowkit_page_scan", None)
    use_cached = isinstance(cached_scans, list) and len(cached_scans) == len(document)
    pages: list[dict[str, Any]] = []
    for index in range(len(document)):
        page = document[index]
        try:
            if use_cached:
                scan = cached_scans[index]
                size = scan["size"]
                rotation = scan["rotation"]
                has_objects = scan["has_objects"]
                raster: bool | None = scan["raster"]
                truncated = scan["truncated"]
                visuals_non_text = scan["visuals_non_text"]
                image_bounds = scan["image_bounds"]
            else:
                objects, truncated = inspect_objects(page)
                has_objects = bool(objects)
                raster = any(obj.type == pdfium.raw.FPDF_PAGEOBJ_IMAGE for obj in objects)
                if truncated and not raster:
                    raster = None  # Absence cannot be established for unvisited descendants.
                visuals_non_text = any(obj.type != pdfium.raw.FPDF_PAGEOBJ_TEXT for obj in objects)
                size = page.get_size()
                rotation = page.get_rotation()
                image_bounds = None
            textpage = page.get_textpage()
            try:
                native_text = textpage.get_text_range()
            finally:
                textpage.close()
            label = document.get_page_label(index) or None
            annotations = pdfium.raw.FPDFPage_GetAnnotCount(page) > 0
            if label is not None and len(label) > 64:
                raise Refusal("invalid_page_label")
            entry: dict[str, Any] = dict(
                size=size, rotation=rotation,
                objects=has_objects or annotations, raster=raster, truncated=truncated,
                visuals=annotations or visuals_non_text,
                nativeText=bool(native_text.strip()),
                label=label,
            )
            if image_bounds is not None:
                entry["imageBounds"] = image_bounds
            pages.append(entry)
        finally:
            page.close()
    return pages


def _map_native_items(
    native: Any,
    pages: list[dict[str, Any]],
    metadata: list[dict[str, Any]],
    blocks: list[dict[str, Any]],
    max_output_bytes: int,
    missing: set[str],
    diagnostics: list[dict[str, Any]],
    structured: bool,
    item_mappers: Sequence[ItemMapper] = (),
) -> None:
    text_bytes = 0
    # UTF-8 length and string buffers per page, kept outside the IR. Pages start empty.
    page_bytes = [0] * len(pages)
    page_parts: list[list[str]] = [[] for _ in pages]

    def flush_page(idx: int) -> None:
        if page_parts[idx]:
            existing = pages[idx]["text"]
            pages[idx]["text"] = existing + "".join(page_parts[idx]) if existing else "".join(page_parts[idx])
            page_parts[idx].clear()

    def flush_all() -> None:
        for idx in range(len(pages)):
            if page_parts[idx]:
                flush_page(idx)

    for item, level in native.iterate_items():
        if item_mappers:
            flush_all()
            handled_by_custom = False
            for mapper in item_mappers:
                if mapper(item, level, pages, metadata, blocks, max_output_bytes, missing, diagnostics, structured):
                    page_bytes = [len(p["text"].encode("utf-8")) for p in pages]
                    text_bytes = sum(page_bytes)
                    if text_bytes > max_output_bytes:
                        raise Refusal("output_limit")
                    handled_by_custom = True
                    break
            if handled_by_custom:
                continue
        if structured and str(item.label) == "table":
            prov_list = getattr(item, "prov", None)
            if prov_list and len(prov_list) == 1 and 1 <= prov_list[0].page_no <= len(pages):
                table_page_idx = prov_list[0].page_no - 1
                flush_page(table_page_idx)
                t_page_bytes: int | None = page_bytes[table_page_idx]
                t_other_bytes: int | None = text_bytes - page_bytes[table_page_idx]
            else:
                t_page_bytes = None
                t_other_bytes = None
            if map_table(
                    item, pages, metadata, blocks, max_output_bytes, missing, diagnostics,
                    page_byte_len=t_page_bytes, other_bytes=t_other_bytes):
                # Pinned Docling cells do not report explicit unit/note/header
                # associations or cross-item continuity. Do not invent them.
                page_no = item.prov[0].page_no - 1
                old_len = page_bytes[page_no]
                new_len = len(pages[page_no]["text"].encode("utf-8"))
                page_bytes[page_no] = new_len
                text_bytes += new_len - old_len
                missing.update(("table_header_associations", "table_units", "table_notes", "table_continuity"))
                diagnostics.append(diagnostic("table_associations_unavailable"))
                continue
        text = getattr(item, "text", "")
        if not text:
            if str(item.label) == "table":
                missing.add("table_structure")
                if structured:
                    diagnostics.append(diagnostic("table_structure_unavailable"))
            if structured and str(item.label) == "formula":
                missing.add("formula_transcription")
                diagnostics.append(diagnostic("formula_representation_unavailable"))
            continue
        if str(item.label) in ("table", "formula"):
            missing.add("table_structure" if str(item.label) == "table" else "formula_structure")
        if not item.prov:
            missing.add("native_locator")
            continue
        for prov in item.prov:
            if not 1 <= prov.page_no <= len(pages):
                raise Refusal("native_page_mismatch")
            page_idx = prov.page_no - 1
            page = pages[page_idx]
            width, height = metadata[page_idx]["size"]
            coordinates = prov.bbox.to_top_left_origin(height).as_tuple()
            geometry = bbox(coordinates, width, height)
            lo, hi = prov.charspan
            if not 0 <= lo < hi <= len(text):
                raise Refusal("native_span_mismatch")
            piece = text[lo:hi]
            encoded = piece.encode("utf-8")
            text_bytes += len(encoded) + 1
            if text_bytes > max_output_bytes:
                raise Refusal("output_limit")
            start = page_bytes[page_idx]
            page_bytes[page_idx] = start + len(encoded) + 1
            page_parts[page_idx].append(piece)
            page_parts[page_idx].append("\n")
            block_id = f"block-{len(blocks) + 1}"
            span = dict(kind="page", blockId=block_id, pageId=page["pageId"],
                        physicalNo=page["physicalNo"], printedLabel=page["printedLabel"],
                        byteStart=start, byteEnd=start + len(encoded), bbox=geometry)
            block_kind = (
                "heading" if str(item.label) in ("title", "section_header")
                else "formula" if structured and str(item.label) == "formula"
                else "text"
            )
            blocks.append(dict(blockId=block_id, kind=block_kind, parentId=None,
                               order=len(blocks), origin="source", spans=[span],
                               provenance=dict(kind="verbatim", supportingRefs=[])))
    flush_all()


def _finalize_pages_and_previews(
    document: Any,
    pages: list[dict[str, Any]],
    metadata: list[dict[str, Any]],
    seen_pages: set[int],
    blocks: list[dict[str, Any]],
    assets: list[Asset],
    refs: list[dict[str, Any]],
    missing: set[str],
    diagnostics: list[dict[str, Any]],
    max_assets: int,
    max_output_bytes: int,
    structured: bool,
) -> None:
    asset_bytes = 0
    for index, (page, meta) in enumerate(zip(pages, metadata)):
        if meta["raster"] and page["text"]:
            missing.add("ocr")
            diagnostics.append(diagnostic("raster_text_coverage_unknown"))
        if index + 1 not in seen_pages:
            page["status"] = "failed"
            missing.add("page_extraction")
        elif not page["text"]:
            if meta["nativeText"]:
                page["status"] = "failed"
                missing.add("text_extraction")
            elif meta.get("truncated", False):
                page["status"] = "skipped"
            elif not meta["objects"]:
                page["status"] = "empty"
                diagnostics.append(diagnostic("blank_page", "info"))
            elif meta["raster"]:
                page["status"] = "skipped"
                missing.add("ocr")
                diagnostics.append(diagnostic("image_only_ocr_unknown"))
            else:
                page["status"] = "empty"
                diagnostics.append(diagnostic("vector_only_page", "info"))
        if meta.get("truncated", False):
            missing.add("object_traversal")
            diagnostics.append(diagnostic("page_object_depth_limit"))
            if page["status"] == "empty":
                page["status"] = "skipped"
        if meta["rotation"]:
            missing.add("rotated_reading_order")
            diagnostics.append(diagnostic("rotated_reading_order_incomplete"))
        # A full-page preview retains vector visuals too; it is never represented
        # as the original embedded image, and no zero-images inference is made.
        if meta["objects"] and (meta["visuals"] or not page["text"]):
            native_page = document[index]
            try:
                png = page_png(native_page)
            finally:
                native_page.close()
            asset_id = f"page-preview-{index + 1}"
            asset_bytes += len(png)
            if len(assets) >= max_assets or asset_bytes > max_output_bytes:
                raise Refusal("output_limit")
            assets.append(Asset(f"{asset_id}.png", png, "image/png"))
            refs.append(dict(assetId=asset_id, mediaType="image/png", digest=sha256(png),
                             byteLength=str(len(png)), pageId=page["pageId"]))
            if structured:
                refs[-1]["bbox"] = bbox((0, 0, *meta["size"]), *meta["size"])
                missing.add("original_visual_bytes")
                diagnostics.append(dict(code="rendered_preview_not_original", severity="warning",
                                        segmentId=page["pageId"]))
            blocks.append(dict(blockId=f"image-{index + 1}", kind="image", parentId=None,
                               order=len(blocks), origin="generated" if structured else "source",
                               spans=[], assetRefs=[asset_id], provenance=dict(
                                   kind="description" if structured else "verbatim",
                                   supportingRefs=[asset_id] if structured else [])))
        page["textDigest"] = sha256(page["text"].encode("utf-8"))


def _assemble_ir(
    job: dict[str, Any],
    pages: list[dict[str, Any]],
    blocks: list[dict[str, Any]],
    assets: list[Asset],
    refs: list[dict[str, Any]],
    missing: set[str],
    diagnostics: list[dict[str, Any]],
    verify_formulas: bool,
    post_processors: Sequence[PostProcessor] = (),
) -> ParsedDocument:
    order_blocks(blocks, refs)
    counts = compute_coverage_counts(pages)
    coverage = dict(
        state="partial" if missing or counts["failed"] else "complete",
        counts=counts,
        missingFeatures=sorted(missing),
        diagnostics=diagnostics[:1024],
    )
    ir = dict(
        schemaVersion="ir-1.0",
        tenantId=job["tenantId"],
        sourceVersionId=job["sourceVersionId"],
        parserSignature=job["parserSignature"],
        pages=pages,
        segments=[],
        blocks=blocks,
        assets=refs,
        coverage=coverage,
    )
    for block in blocks:
        if block["kind"] == "formula":
            retain_formula(ir, block["blockId"], verify_ast=verify_formulas)
    for processor in post_processors:
        processor(ir, assets, job)
    if ir.get("tenantId") != job["tenantId"] or ir.get("sourceVersionId") != job["sourceVersionId"]:
        raise Refusal("identity_mismatch", "denied")
    if ir.get("parserSignature") != job["parserSignature"]:
        raise Refusal("profile_mismatch")
    if len(ir["coverage"]["diagnostics"]) > 1024:
        ir["coverage"]["diagnostics"] = ir["coverage"]["diagnostics"][:1024]
    ir_bytes = canonical(ir)
    if (len(assets) > job["limits"]["maxAssets"]
            or len(ir_bytes) + sum(len(a.data) for a in assets) > int(job["limits"]["maxOutputBytes"])):
        raise Refusal("output_limit")
    return ParsedDocument(ir, tuple(assets), ir_bytes=ir_bytes)


def map_document(
    native: Any,
    document: Any,
    metadata: list[dict[str, Any]],
    job: dict[str, Any],
    structured: bool = False,
    verify_formulas: bool = False,
    *,
    item_mappers: Sequence[ItemMapper] = (),
    post_processors: Sequence[PostProcessor] = (),
) -> ParsedDocument:
    structured = structured or verify_formulas
    pages = [
        dict(pageId=f"page-{i + 1}", physicalNo=i + 1, printedLabel=m["label"],
             text="", textDigest=sha256(b""), status="ok")
        for i, m in enumerate(metadata)
    ]
    blocks: list[dict[str, Any]] = []
    assets: list[Asset] = []
    refs: list[dict[str, Any]] = []
    diagnostics: list[dict[str, Any]] = []
    missing: set[str] = set()
    max_output_bytes = int(job["limits"]["maxOutputBytes"])
    max_assets = int(job["limits"]["maxAssets"])

    _map_native_items(
        native, pages, metadata, blocks, max_output_bytes, missing, diagnostics, structured,
        item_mappers=item_mappers,
    )
    _finalize_pages_and_previews(
        document, pages, metadata, set(native.pages), blocks, assets, refs,
        missing, diagnostics, max_assets, max_output_bytes, structured,
    )
    return _assemble_ir(
        job, pages, blocks, assets, refs, missing, diagnostics, verify_formulas,
        post_processors=post_processors,
    )


def parse(
    source: bytes,
    envelope: Envelope,
    model_root: Path = ROOT / "models",
    structured: bool = False,
    verify_formulas: bool = False,
    *,
    item_mappers: Sequence[ItemMapper] = (),
    post_processors: Sequence[PostProcessor] = (),
) -> ParsedDocument:
    with offline_environment():
        return _parse(
            source,
            envelope,
            model_root=model_root,
            structured=structured or verify_formulas,
            verify_formulas=verify_formulas,
            item_mappers=item_mappers,
            post_processors=post_processors,
        )


def _parse(
    source: bytes,
    envelope: Envelope,
    model_root: Path = ROOT / "models",
    structured: bool = False,
    verify_formulas: bool = False,
    *,
    item_mappers: Sequence[ItemMapper] = (),
    post_processors: Sequence[PostProcessor] = (),
) -> ParsedDocument:
    from docling.datamodel.base_models import DocumentStream
    from ...profiles import DOCLING, FORMULA_SYMPY_VERIFY, STRUCTURE

    profile = FORMULA_SYMPY_VERIFY if verify_formulas else STRUCTURE if structured else DOCLING
    job = verify_envelope_and_assets(
        source,
        envelope,
        profile,
        model_root,
        check_dependencies=verify_dependencies,
        check_models=verify_models,
    )
    if structured or verify_formulas:
        from ...structure.qualification import verify
        verify()
    with open(os.devnull, "w") as sink, redirect_stdout(sink), redirect_stderr(sink):
        with open_pdf(source, job["limits"]["maxPages"]) as document:
            metadata = preflight(document)
            try:
                engine = converter(model_root, job["limits"]["wallSeconds"])
                converted = engine.convert(DocumentStream(name="source.pdf", stream=BytesIO(source)),
                                           raises_on_error=False, max_num_pages=job["limits"]["maxPages"])
            except (AttributeError, TypeError, ValueError, ImportError):
                raise Refusal("docling_api_incompatible") from None
            return map_document(
                converted.document,
                document,
                metadata,
                job,
                structured=structured or verify_formulas,
                verify_formulas=verify_formulas,
                item_mappers=item_mappers,
                post_processors=post_processors,
            )
