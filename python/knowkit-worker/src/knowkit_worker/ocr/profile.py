"""Exact, build-qualified profiles. Automatic language/engine selection is absent."""

from collections.abc import Mapping
from dataclasses import dataclass, replace
from functools import partial
from pathlib import Path
from typing import Any

from ..protocol import Refusal, fingerprint
from ..parsers.pdf.qualification import ROOT as PDF_ROOT, ready as pdf_ready
from .qualification import NATIVE, ready, record, model_fingerprint


DEFAULT_OCR_SCALE = 3
DEFAULT_OCR_PSM = 3
DEFAULT_OCR_CONFIDENCE_THRESHOLD = 700
DEFAULT_OCR_MAX_REGIONS_PER_PAGE = 128
DEFAULT_OCR_THREADS = 2


@dataclass(frozen=True)
class OcrLanguageSpec:
    """Explicit OCR language specification mapping a Tesseract language code to its expected OSD script."""

    code: str
    expected_script: str

    def __post_init__(self) -> None:
        if not isinstance(self.code, str) or not self.code.strip():
            raise ValueError("OcrLanguageSpec.code must be a non-empty string")
        if not isinstance(self.expected_script, str) or not self.expected_script.strip():
            raise ValueError("OcrLanguageSpec.expected_script must be a non-empty string")


@dataclass(frozen=True)
class OcrTuning:
    """Pinned OCR tuning parameters extracted from Profile.options with exact backwards-compatible defaults."""

    scale: int = DEFAULT_OCR_SCALE
    psm: int = DEFAULT_OCR_PSM
    confidence_threshold: int = DEFAULT_OCR_CONFIDENCE_THRESHOLD
    max_regions_per_page: int = DEFAULT_OCR_MAX_REGIONS_PER_PAGE
    threads: int = DEFAULT_OCR_THREADS


def _checked_int(options: Mapping[str, Any], key: str, default: int, lo: int, hi: int) -> int:
    value = options.get(key, default)
    if isinstance(value, bool) or not isinstance(value, int) or not lo <= value <= hi:
        raise Refusal("ocr_options_incompatible")
    return value


def tuning_from_options(options: Mapping[str, Any] | None = None) -> OcrTuning:
    """Extract validated OCR tuning parameters from Profile.options, falling back to exact current defaults."""
    opts = {} if options is None else options
    return OcrTuning(
        scale=_checked_int(opts, "scale", DEFAULT_OCR_SCALE, 1, 8),
        psm=_checked_int(opts, "psm", DEFAULT_OCR_PSM, 0, 13),
        confidence_threshold=_checked_int(opts, "confidenceThreshold", DEFAULT_OCR_CONFIDENCE_THRESHOLD, 0, 1000),
        max_regions_per_page=_checked_int(opts, "maxRegionsPerPage", DEFAULT_OCR_MAX_REGIONS_PER_PAGE, 1, 2048),
        threads=_checked_int(opts, "threads", DEFAULT_OCR_THREADS, 1, 16),
    )


class OcrLanguageRegistry:
    """Explicit registry of approved OCR language specs (no automatic language discovery)."""

    def __init__(self, specs: Mapping[str, OcrLanguageSpec] | None = None, *, frozen: bool = False) -> None:
        self._specs: dict[str, OcrLanguageSpec] = {}
        self._frozen = False
        if specs is not None:
            for code, spec in specs.items():
                if not isinstance(spec, OcrLanguageSpec):
                    raise TypeError("OcrLanguageRegistry entries must be OcrLanguageSpec instances")
                if code != spec.code:
                    raise ValueError(f"Language key {code!r} does not match spec.code {spec.code!r}")
                self._specs[code] = spec
        self._frozen = bool(frozen)

    @property
    def frozen(self) -> bool:
        return self._frozen

    def register(self, spec: OcrLanguageSpec, *, replace: bool = False) -> "OcrLanguageRegistry":
        if self._frozen:
            raise RuntimeError("OcrLanguageRegistry is frozen")
        if not isinstance(spec, OcrLanguageSpec):
            raise TypeError("spec must be an OcrLanguageSpec instance")
        if not replace and spec.code in self._specs:
            raise ValueError(f"OCR language already registered: {spec.code}")
        self._specs[spec.code] = spec
        return self

    def freeze(self) -> "OcrLanguageRegistry":
        self._frozen = True
        return self

    def lookup(self, code: str) -> OcrLanguageSpec:
        spec = self._specs.get(code)
        if spec is None:
            raise Refusal("ocr_language_not_approved")
        return spec

    def codes(self) -> tuple[str, ...]:
        return tuple(self._specs.keys())

    def __contains__(self, code: object) -> bool:
        return code in self._specs

    @classmethod
    def default_registry(cls, *, frozen: bool = False) -> "OcrLanguageRegistry":
        return cls(
            {
                "eng": OcrLanguageSpec("eng", "Latin"),
                "rus": OcrLanguageSpec("rus", "Cyrillic"),
            },
            frozen=frozen,
        )


DEFAULT_LANGUAGE_REGISTRY = OcrLanguageRegistry.default_registry(frozen=True)


def resolve_language_spec(
    language: str,
    languages: OcrLanguageRegistry | Mapping[str, OcrLanguageSpec] | None = None,
) -> OcrLanguageSpec:
    if languages is None:
        return DEFAULT_LANGUAGE_REGISTRY.lookup(language)
    if isinstance(languages, OcrLanguageRegistry):
        return languages.lookup(language)
    spec = languages.get(language)
    if spec is None:
        raise Refusal("ocr_language_not_approved")
    return spec


def descriptor(
    language: str = "eng",
    *,
    languages: OcrLanguageRegistry | Mapping[str, OcrLanguageSpec] | None = None,
    option_overrides: Mapping[str, Any] | None = None,
):
    from ..profiles import DOCLING
    from ..models import Profile

    spec = resolve_language_spec(language, languages)
    options: dict[str, Any] = {
        **DOCLING.options, "profile": f"docling-pdf-ocr-{spec.code}-v1", "ocr": True,
        "ocrEngine": "TesseractCliOcrOptions", "language": spec.code,
        "modelFingerprint": model_fingerprint(spec.code),
        "ocrQualificationDigest": fingerprint("knowkit:ocr-qualification:v1", record()),
        "selection": "raster-regions-on-original-pages-v1", "scale": DEFAULT_OCR_SCALE, "psm": DEFAULT_OCR_PSM,
        "ocrGeometry": "actual-rendered-pixels-half-even-millionths-v1",
        "confidenceThreshold": DEFAULT_OCR_CONFIDENCE_THRESHOLD,
        "maxRegionsPerPage": DEFAULT_OCR_MAX_REGIONS_PER_PAGE, "wordSeparator": "\n",
        "orientation": "osd-explicit-script-no-language-switch-v1",
    }
    if option_overrides:
        allowed_tuning = {"scale", "psm", "confidenceThreshold", "maxRegionsPerPage", "threads"}
        unknown = set(option_overrides) - allowed_tuning
        if unknown:
            raise ValueError(f"Unsupported OCR option_overrides keys: {sorted(unknown)}")
        options.update(option_overrides)
        tuning_from_options(options)
    return Profile(f"docling-pdf-ocr-{spec.code}-v1", "docling", "2.148.0", options)


def ocr_profile(
    language: str = "eng",
    *,
    native_root: Path = NATIVE,
    model_root: Path = PDF_ROOT / "models",
    activate: bool = True,
    languages: OcrLanguageRegistry | Mapping[str, OcrLanguageSpec] | None = None,
    option_overrides: Mapping[str, Any] | None = None,
):
    profile = descriptor(language, languages=languages, option_overrides=option_overrides)
    if not activate or not pdf_ready(model_root):
        return profile
    from .engine import parse

    capabilities = ("parser.text", "parser.images")
    if ready(native_root):
        capabilities += ("parser.ocr",)
    return replace(
        profile,
        parse=partial(
            parse,
            language=language,
            native_root=native_root,
            model_root=model_root,
            profile=profile,
            languages=languages,
        ),
        capabilities=capabilities,
    )
