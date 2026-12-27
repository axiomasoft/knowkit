"""Page/region orchestration around the frozen Docling Tesseract CLI engine.

Native layout uses the qualified text mapper unchanged. Raster-region OCR calls
Docling's pinned TSV/OSD implementation; no OCR engine is reimplemented here.
"""

from __future__ import annotations

from collections.abc import Mapping
from contextlib import redirect_stderr, redirect_stdout
from decimal import Decimal, ROUND_HALF_EVEN
from io import BytesIO
import os
from pathlib import Path
import subprocess
import tempfile
from typing import Any

from ..models import ParsedDocument, Profile
from ..parsers.pdf.engine import converter, map_document, preflight
from ..parsers.pdf.ir_finalize import (
    compute_coverage_counts,
    order_blocks,
    verify_envelope_and_assets,
)
from ..parsers.pdf.qualification import verify_dependencies, verify_models
from ..protocol import Envelope, Refusal, canonical, sha256
from ..rendering.pdf import bbox, dimensions, inspect_objects, open_pdf, page_png
from ..runtime import offline_environment
from .metadata import OcrMetadata
from .profile import (
    DEFAULT_OCR_CONFIDENCE_THRESHOLD,
    DEFAULT_OCR_PSM,
    DEFAULT_OCR_SCALE,
    DEFAULT_OCR_THREADS,
    OcrLanguageRegistry,
    OcrLanguageSpec,
    OcrTuning,
    resolve_language_spec,
    tuning_from_options,
)
from .qualification import NATIVE, verify_native


def diagnostic(ir: dict[str, Any], page_id: str, code: str, severity: str = "warning") -> None:
    ir["coverage"]["diagnostics"].append(dict(segmentId=page_id, code=code, severity=severity))


def _regions_from_bounds(
    image_bounds: list[tuple[float, float, float, float]],
    width: float,
    height: float,
    rotation: int,
) -> list[tuple[float, float, float, float]]:
    result: list[tuple[float, float, float, float]] = []
    seen: set[tuple[float, float, float, float]] = set()
    for left, bottom, right, top in image_bounds:
        coordinates = {
            0: (left, height - top, right, height - bottom),
            90: (bottom, left, top, right),
            180: (width - right, bottom, width - left, top),
            270: (width - top, height - right, width - bottom, height - left),
        }[rotation]
        # A clipped/out-of-page raster cannot certify full region coverage.
        bbox(coordinates, width, height)
        if coordinates not in seen:
            seen.add(coordinates)
            result.append(coordinates)
    return sorted(result, key=lambda box: (box[1], box[0], box[3], box[2]))


def regions(page: Any) -> list[tuple[float, float, float, float]]:
    """PDFium object coordinates -> displayed top-left coordinates, once."""
    import pypdfium2 as pdfium

    width, height = page.get_size()
    rotation = page.get_rotation()
    objects, truncated = inspect_objects(page)
    if truncated:
        raise Refusal("page_object_depth_limit")
    image_bounds = [
        obj.get_bounds()
        for obj in objects
        if obj.type == pdfium.raw.FPDF_PAGEOBJ_IMAGE
    ]
    return _regions_from_bounds(image_bounds, width, height, rotation)


def cli_model(
    language: str,
    root: Path,
    *,
    scale: int = DEFAULT_OCR_SCALE,
    psm: int = DEFAULT_OCR_PSM,
    threads: int = DEFAULT_OCR_THREADS,
) -> Any:
    try:
        from docling.datamodel.accelerator_options import AcceleratorDevice, AcceleratorOptions
        from docling.datamodel.pipeline_options import OcrMode, TesseractCliOcrOptions
        from docling.models.stages.ocr.tesseract_ocr_cli_model import TesseractOcrCliModel

        options = TesseractCliOcrOptions(lang=[language], path=str(root / "tessdata"),
                                         tesseract_cmd=str(root / "bin/tesseract"), psm=psm,
                                         scale=scale, mode=OcrMode.DEFAULT, replace_broken_text_layer=False)
        if (options.lang != [language] or options.psm != psm or options.scale != scale
                or options.mode != OcrMode.DEFAULT or options.replace_broken_text_layer
                or options.path != str(root / "tessdata")
                or options.tesseract_cmd != str(root / "bin/tesseract")):
            raise Refusal("ocr_options_incompatible")
        return TesseractOcrCliModel(True, None, options,
                                   AcceleratorOptions(device=AcceleratorDevice.CPU, num_threads=threads))
    except (ImportError, AttributeError, TypeError, ValueError):
        raise Refusal("ocr_options_incompatible") from None


def recognize(
    model: Any,
    image: Any,
    language: str,
    temp_bytes: int,
    *,
    expected_script: str | None = None,
    languages: OcrLanguageRegistry | Mapping[str, OcrLanguageSpec] | None = None,
) -> tuple[list[Any], int, str | None]:
    """OSD checks script/orientation, never chooses an engine or language."""
    from docling.models.stages.ocr.tesseract_ocr_cli_model import _parse_orientation

    script_name = expected_script if expected_script is not None else resolve_language_spec(language, languages).expected_script
    orientation, verified = 0, False
    encoded = BytesIO()
    image.save(encoded, format="PNG", dpi=(216, 216))
    if encoded.tell() > temp_bytes:
        raise Refusal("ocr_temp_limit")
    with tempfile.NamedTemporaryFile(suffix=".png") as temporary:
        temporary.write(encoded.getvalue())
        temporary.flush()
        try:
            osd = model._perform_osd(temporary.name)
            script = osd.loc[osd["key"] == "Script", "value"].tolist()
            orientation = _parse_orientation(osd)
            verified = bool(script) and script[0].strip() == script_name
            if script and not verified:
                return [], orientation, "ocr_language_mismatch"
        except subprocess.CalledProcessError:
            pass
        if orientation:
            return [], orientation, "ocr_rotated_region_incomplete"
        rows = model._run_tesseract(temporary.name, None)
        return list(rows.itertuples(index=False)), 0, None if verified else "ocr_language_unverified"


def _source_boxes(ir: dict[str, Any], page_id: str) -> list[dict[str, Any]]:
    return [
        span["bbox"]
        for block in ir["blocks"]
        if block["origin"] == "source"
        for span in block["spans"]
        if span["pageId"] == page_id
    ]


def append_word(
    ir: dict[str, Any],
    page: dict[str, Any],
    row: Any,
    coordinates: tuple[float, float, float, float],
    size: tuple[float, float],
    image_size: tuple[float, float],
    language: str,
    fingerprint: str,
    *,
    source_boxes: list[dict[str, Any]] | None = None,
    confidence_threshold: int = DEFAULT_OCR_CONFIDENCE_THRESHOLD,
    page_parts: list[str] | None = None,
    page_byte_len: list[int] | None = None,
) -> bool:
    confidence = Decimal(str(row.conf))
    if not confidence.is_finite() or not 0 <= confidence <= 100:
        raise Refusal("ocr_confidence_invalid")
    confidence_tenths = int((confidence * 10).to_integral_value(rounding=ROUND_HALF_EVEN))
    left, top, right, bottom = coordinates
    width, height = image_size
    # A positive PDF region can round to an empty raster crop. Do not divide by it.
    if width <= 0 or height <= 0:
        raise Refusal("invalid_geometry")
    box = bbox((left + float(row.left) * (right - left) / width,
                top + float(row.top) * (bottom - top) / height,
                left + (float(row.left) + float(row.width)) * (right - left) / width,
                top + (float(row.top) + float(row.height)) * (bottom - top) / height), *size)
    existing_boxes = _source_boxes(ir, page["pageId"]) if source_boxes is None else source_boxes
    for existing in existing_boxes:
        if overlaps(box, existing):
            return False
    metadata = OcrMetadata(page["physicalNo"], len(ir["blocks"]) + 1, language,
                           fingerprint, confidence_tenths)
    block_id = metadata.block_id()
    text = str(row.text)
    if not text.strip():
        return False
    encoded_len = len(text.encode())
    if page_parts is not None and page_byte_len is not None:
        start = page_byte_len[0]
        page_parts.append(text)
        page_parts.append("\n")
        page_byte_len[0] = start + encoded_len + 1
    else:
        start = len(page["text"].encode())
        page["text"] += text + "\n"
    ir["blocks"].append(dict(blockId=block_id, kind="text", parentId=None,
        order=len(ir["blocks"]), origin="ocr", spans=[dict(kind="page", blockId=block_id,
        pageId=page["pageId"], physicalNo=page["physicalNo"], printedLabel=page["printedLabel"],
        byteStart=start, byteEnd=start + encoded_len, bbox=box)],
        provenance=dict(kind="verbatim", supportingRefs=[f"page-preview-{page['physicalNo']}"])))
    return confidence_tenths < confidence_threshold


def overlaps(a: dict[str, int], b: dict[str, int]) -> bool:
    intersection = max(0, min(a["x1"], b["x1"]) - max(a["x0"], b["x0"])) * max(
        0, min(a["y1"], b["y1"]) - max(a["y0"], b["y0"]))
    return intersection * 2 > (a["x1"] - a["x0"]) * (a["y1"] - a["y0"])


def process_regions(
    ir: dict[str, Any],
    document: Any,
    metadata: list[dict[str, Any]],
    language: str,
    root: Path,
    job: dict[str, Any],
    fingerprint: str,
    *,
    options: Mapping[str, Any] | None = None,
    languages: OcrLanguageRegistry | Mapping[str, OcrLanguageSpec] | None = None,
) -> None:
    from PIL import Image

    tuning = tuning_from_options(options)
    expected_script = resolve_language_spec(language, languages).expected_script
    try:
        verify_native(root)
    except Refusal as refusal:
        if refusal.outcome != "unavailable":
            raise
        for page, meta in zip(ir["pages"], metadata):
            if meta["raster"]:
                diagnostic(ir, page["pageId"], "ocr_assets_missing")
        return
    model = cli_model(language, root, scale=tuning.scale, psm=tuning.psm, threads=tuning.threads)
    max_output_bytes = int(job["limits"]["maxOutputBytes"])
    approx_bytes: int | None = None
    for index, (page, meta) in enumerate(zip(ir["pages"], metadata)):
        if not meta["raster"] or index >= job["limits"]["maxPages"]:
            continue
        if approx_bytes is None:
            approx_bytes = len(canonical(ir))
        native = document[index]
        try:
            image_bounds = meta.get("imageBounds")
            if image_bounds is not None and not meta.get("truncated", False):
                boxes = _regions_from_bounds(image_bounds, *meta["size"], meta["rotation"])
            else:
                boxes = regions(native)
            if len(boxes) > tuning.max_regions_per_page:
                raise Refusal("ocr_region_limit")
            if len(boxes) > 1:
                diagnostic(ir, page["pageId"], "ocr_region_order_unverified")
                approx_bytes += 256
            size = meta["size"] if "size" in meta else native.get_size()
            dimensions(*size, tuning.scale)
            image = Image.open(BytesIO(page_png(native, tuning.scale)))
            try:
                for coordinates in boxes:
                    text_before = len(page["text"])
                    blocks_before = len(ir["blocks"])
                    diags_before = len(ir["coverage"]["diagnostics"])
                    process_region(
                        ir, page, image, coordinates, size, model, language,
                        int(job["limits"]["tempBytes"]), fingerprint,
                        confidence_threshold=tuning.confidence_threshold,
                        expected_script=expected_script,
                        languages=languages,
                    )
                    added_chars = len(page["text"]) - text_before
                    added_blocks = len(ir["blocks"]) - blocks_before
                    added_diags = len(ir["coverage"]["diagnostics"]) - diags_before
                    # Conservative upper bound: each char <= 6 JSON bytes (\uXXXX),
                    # each OCR block < 1024 bytes, each diagnostic < 256 bytes, status delta <= 16.
                    approx_bytes += added_chars * 6 + added_blocks * 1024 + added_diags * 256 + 16
                    if approx_bytes > max_output_bytes:
                        exact_bytes = len(canonical(ir))
                        if exact_bytes > max_output_bytes:
                            raise Refusal("output_limit")
                        approx_bytes = exact_bytes
            finally:
                image.close()
        finally:
            native.close()


def process_region(
    ir: dict[str, Any],
    page: dict[str, Any],
    image: Any,
    coordinates: tuple[float, float, float, float],
    size: tuple[float, float],
    model: Any,
    language: str,
    temp_bytes: int,
    fingerprint: str,
    *,
    confidence_threshold: int = DEFAULT_OCR_CONFIDENCE_THRESHOLD,
    expected_script: str | None = None,
    languages: OcrLanguageRegistry | Mapping[str, OcrLanguageSpec] | None = None,
) -> None:
    crop_box = tuple(round(value * image.size[i % 2] / size[i % 2]) for i, value in enumerate(coordinates))
    crop = image.crop(crop_box)
    page_parts: list[str] = [page["text"]] if page["text"] else []
    initial_parts = len(page_parts)
    page_byte_len = [len(page["text"].encode())]
    try:
        if expected_script is None and languages is None:
            rows, _orientation, issue = recognize(model, crop, language, temp_bytes)
        else:
            rows, _orientation, issue = recognize(
                model, crop, language, temp_bytes,
                expected_script=expected_script,
                languages=languages,
            )
        low_confidence = False
        source_boxes = _source_boxes(ir, page["pageId"])
        for row in rows:
            # The crop rounds to real rendered pixels. Restore that actual
            # offset, not the ideal PDF region, before one bbox normalization.
            low_confidence |= append_word(
                ir, page, row, crop_box, image.size, crop.size, language, fingerprint,
                source_boxes=source_boxes,
                confidence_threshold=confidence_threshold,
                page_parts=page_parts,
                page_byte_len=page_byte_len,
            )
    except subprocess.CalledProcessError:
        rows, issue = [], "ocr_backend_failed"
        low_confidence = False
    finally:
        if len(page_parts) > initial_parts:
            page["text"] = "".join(page_parts)
        crop.close()
    if issue:
        diagnostic(ir, page["pageId"], issue)
    if low_confidence:
        diagnostic(ir, page["pageId"], "ocr_low_confidence")
    if not rows:
        diagnostic(ir, page["pageId"], "ocr_unreadable_region")
        if not page["text"]:
            page["status"] = "failed"
    elif page["text"]:
        page["status"] = "ok"
    diagnostic(ir, page["pageId"], f"ocr_lang_{language}", "info")


def finalize(ir: dict[str, Any], metadata: list[dict[str, Any]], job: dict[str, Any]) -> None:
    # Remove only the baseline's OCR-unknown diagnosis, after every region on
    # that original page was attempted; table/rotation/layout gaps remain.
    diagnostics = ir["coverage"]["diagnostics"]
    diagnostics[:] = [d for d in diagnostics if d["code"] not in
                      ("raster_text_coverage_unknown", "image_only_ocr_unknown")]
    missing = set(ir["coverage"]["missingFeatures"]) - {"ocr"}
    failures = {d.get("segmentId") for d in diagnostics if d["code"].startswith("ocr_") and d["severity"] != "info"}
    for index, (page, meta) in enumerate(zip(ir["pages"], metadata)):
        if meta.get("truncated", False):
            missing.add("object_traversal")
            diagnostic(ir, page["pageId"], "page_object_depth_limit")
            if page["status"] == "empty":
                page["status"] = "skipped"
        if meta["raster"] and meta["nativeText"]:
            missing.add("mixed_reading_order")
            diagnostic(ir, page["pageId"], "mixed_reading_order_incomplete")
        if index >= job["limits"]["maxPages"]:
            page["status"] = "skipped"
            missing.add("page_limit")
            diagnostic(ir, page["pageId"], "ocr_page_limit")
        if meta["raster"] and (page["pageId"] in failures or page["status"] in ("failed", "skipped")):
            missing.add("ocr")
        page["textDigest"] = sha256(page["text"].encode())
    ir["coverage"].update(
        state="partial" if missing else "complete",
        missingFeatures=sorted(missing),
        counts=compute_coverage_counts(ir["pages"]),
    )
    order_blocks(ir["blocks"], ir["assets"])
    if len(diagnostics) > 1024:
        raise Refusal("output_limit")


def parse(
    source: bytes,
    envelope: Envelope,
    *,
    language: str,
    native_root: Path,
    model_root: Path,
    profile: Profile | None = None,
    languages: OcrLanguageRegistry | Mapping[str, OcrLanguageSpec] | None = None,
) -> ParsedDocument:
    with offline_environment(native_root):
        return _parse(
            source,
            envelope,
            language=language,
            native_root=native_root,
            model_root=model_root,
            profile=profile,
            languages=languages,
        )


def _parse(
    source: bytes,
    envelope: Envelope,
    *,
    language: str,
    native_root: Path,
    model_root: Path,
    profile: Profile | None = None,
    languages: OcrLanguageRegistry | Mapping[str, OcrLanguageSpec] | None = None,
) -> ParsedDocument:
    from docling.datamodel.base_models import DocumentStream
    from .profile import descriptor

    active_profile = descriptor(language, languages=languages) if profile is None else profile
    job = verify_envelope_and_assets(
        source,
        envelope,
        active_profile,
        model_root,
        check_dependencies=verify_dependencies,
        check_models=verify_models,
    )
    with open(os.devnull, "w") as sink, redirect_stdout(sink), redirect_stderr(sink):
        with open_pdf(source, 500) as document:
            metadata = preflight(document)
            limit = min(len(metadata), job["limits"]["maxPages"])
            try:
                engine = converter(model_root, job["limits"]["wallSeconds"])
                converted = engine.convert(DocumentStream(name="source.pdf", stream=BytesIO(source)),
                    raises_on_error=False, page_range=(1, limit))
            except (AttributeError, TypeError, ValueError, ImportError, KeyError, IndexError):
                raise Refusal("ocr_options_incompatible") from None
            parsed = map_document(converted.document, document, metadata[:limit], job)
            ir = parsed.ir
            for index in range(limit, len(metadata)):
                ir["pages"].append(dict(pageId=f"page-{index + 1}", physicalNo=index + 1,
                    printedLabel=metadata[index]["label"], text="", textDigest=sha256(b""), status="skipped"))
            if tuning_from_options(active_profile.options) == OcrTuning() and languages is None:
                process_regions(
                    ir, document, metadata, language, native_root, job,
                    active_profile.options["modelFingerprint"],
                )
            else:
                process_regions(
                    ir, document, metadata, language, native_root, job,
                    active_profile.options["modelFingerprint"],
                    options=active_profile.options,
                    languages=languages,
                )
            finalize(ir, metadata, job)
            ir_bytes = canonical(ir)
            if len(ir_bytes) + sum(len(a.data) for a in parsed.assets) > int(job["limits"]["maxOutputBytes"]):
                raise Refusal("output_limit")
            return ParsedDocument(ir, parsed.assets, ir_bytes=ir_bytes)
