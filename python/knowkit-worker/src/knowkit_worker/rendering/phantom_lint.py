"""PhantomLint PDF structural and invisible-text sanitization."""

from __future__ import annotations

import ctypes
import math
import re

from ..protocol import Refusal

ACTIVE_PDF_NAMES = frozenset({
    "JavaScript",
    "JS",
    "Launch",
    "OpenAction",
    "AA",
    "RichMedia",
    "EmbeddedFiles",
    "SubmitForm",
    "GoToR",
    "ImportData",
})

MIN_VISIBLE_FONT_SIZE_PT = 1.0
_INVISIBLE_RENDER_MODE = 3

_STREAM_RE = re.compile(rb"\bstream\r?\n.*?\bendstream\b", re.DOTALL)
_NAME_TOKEN_RE = re.compile(rb"/([A-Za-z0-9_.#+-]+)")
_HEX_ESCAPE_RE = re.compile(rb"#([0-9A-Fa-f]{2})")


def _decode_pdf_name(raw_name: bytes) -> str:
    decoded = _HEX_ESCAPE_RE.sub(lambda m: bytes([int(m.group(1), 16)]), raw_name)
    return decoded.decode("latin1")


def scan_pdf_active_threats(source: bytes) -> tuple[str, ...]:
    """Scan non-stream PDF object dictionaries for active actions and embedded threats."""
    outside_streams = _STREAM_RE.sub(b" ", source)
    found: list[str] = []
    seen: set[str] = set()
    for match in _NAME_TOKEN_RE.finditer(outside_streams):
        name = _decode_pdf_name(match.group(1))
        if name in ACTIVE_PDF_NAMES and name not in seen:
            seen.add(name)
            found.append(name)
    return tuple(found)


def assert_safe_pdf_bytes(source: bytes) -> None:
    """Fail closed if the PDF declares active actions, scripts, or embedded payloads."""
    if scan_pdf_active_threats(source):
        raise Refusal("active_pdf_denied", "denied")


def is_phantom_text_object(page_obj, page_width: float, page_height: float) -> bool:
    """Return True if a PDFium text object is invisible, microscopic, transparent, or off-page."""
    import pypdfium2 as pdfium

    font_size = ctypes.c_float(0.0)
    if pdfium.raw.FPDFTextObj_GetFontSize(page_obj, ctypes.byref(font_size)):
        if not math.isfinite(font_size.value) or font_size.value < MIN_VISIBLE_FONT_SIZE_PT:
            return True

    render_mode = pdfium.raw.FPDFTextObj_GetTextRenderMode(page_obj)
    if render_mode == _INVISIBLE_RENDER_MODE:
        return True

    r, g, b, a = ctypes.c_uint(0), ctypes.c_uint(0), ctypes.c_uint(0), ctypes.c_uint(0)
    if pdfium.raw.FPDFPageObj_GetFillColor(page_obj, ctypes.byref(r), ctypes.byref(g), ctypes.byref(b), ctypes.byref(a)):
        if a.value == 0:
            return True

    left, bottom, right, top = ctypes.c_float(0.0), ctypes.c_float(0.0), ctypes.c_float(0.0), ctypes.c_float(0.0)
    if pdfium.raw.FPDFPageObj_GetBounds(page_obj, ctypes.byref(left), ctypes.byref(bottom), ctypes.byref(right), ctypes.byref(top)):
        if (right.value <= 0.0 or top.value <= 0.0
                or left.value >= page_width or bottom.value >= page_height):
            return True

    return False


def detect_phantom_text_boxes(page, width: float, height: float) -> list[tuple[float, float, float, float]]:
    """Collect bottom-left bounding boxes (l, b, r, t) of phantom text objects on a PDF page."""
    import pypdfium2 as pdfium

    boxes: list[tuple[float, float, float, float]] = []
    for obj in page.get_objects(max_depth=32):
        if obj.type != pdfium.raw.FPDF_PAGEOBJ_TEXT:
            continue
        if not is_phantom_text_object(obj, width, height):
            continue
        left, bottom, right, top = ctypes.c_float(0.0), ctypes.c_float(0.0), ctypes.c_float(0.0), ctypes.c_float(0.0)
        if pdfium.raw.FPDFPageObj_GetBounds(obj, ctypes.byref(left), ctypes.byref(bottom), ctypes.byref(right), ctypes.byref(top)):
            boxes.append((left.value, bottom.value, right.value, top.value))
        else:
            boxes.append((0.0, 0.0, width, height))
    return boxes


def is_offpage_or_phantom_box(
    top_left_coords: tuple[float, float, float, float],
    width: float,
    height: float,
    phantom_boxes: list[tuple[float, float, float, float]],
) -> bool:
    """Return True if a top-left bbox lies outside visible page bounds or overlaps a phantom text box."""
    x0, y0, x1, y1 = top_left_coords
    if not all(not isinstance(v, bool) and math.isfinite(v) for v in top_left_coords):
        return True
    if x1 <= 0.0 or y1 <= 0.0 or x0 >= width or y0 >= height or x0 < 0.0 or y0 < 0.0 or x1 > width or y1 > height:
        return True
    # Compare against PDFium bottom-left boxes converted to top-left space.
    for bl_l, bl_b, bl_r, bl_t in phantom_boxes:
        p_x0, p_y0, p_x1, p_y1 = bl_l, height - bl_t, bl_r, height - bl_b
        ix0, iy0 = max(x0, p_x0), max(y0, p_y0)
        ix1, iy1 = min(x1, p_x1), min(y1, p_y1)
        if ix1 > ix0 and iy1 > iy0:
            inter_area = (ix1 - ix0) * (iy1 - iy0)
            item_area = max((x1 - x0) * (y1 - y0), 1e-9)
            if inter_area / item_area >= 0.5:
                return True
    return False
