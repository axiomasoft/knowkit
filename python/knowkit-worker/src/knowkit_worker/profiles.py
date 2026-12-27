"""Activate local parser runners only after explicit dependency/asset qualification."""

from collections.abc import Iterator, Mapping
from dataclasses import replace
from typing import Any

from .models import Asset, ParsedDocument, Profile

from .protocol import Refusal, fingerprint
from .parsers.pdf.qualification import ROOT as PDF_ROOT, ready as pdf_ready, record as pdf_record
from .ocr.profile import ocr_profile
from .structure.formula_limits import MAX_BRACE_DEPTH, MAX_LATEX_BYTES, MAX_PARSE_MS
from .structure.qualification import ready as structure_ready, record as structure_record


DOCLING = Profile("docling-pdf-text-v1", "docling", "2.148.0",
                  {"parser": "docling", "revision": "2.148.0", "ocr": False,
                   "network": False, "profile": "docling-pdf-text-v1",
                   "qualificationDigest": fingerprint("knowkit:pdf-qualification:v1", pdf_record()),
                   "readingOrder": "docling-native-v1", "geometry": "rotated-half-even-millionths-v1",
                   "tables": False, "formulas": False, "renderPixels": 16_000_000})


STRUCTURE = replace(DOCLING, id="docling-pdf-structure-v1", options={
    **DOCLING.options, "profile": "docling-pdf-structure-v1", "structureRetention": "native-ir-retention-v1",
    "qualificationDigest": fingerprint("knowkit:structure-qualification:v1", structure_record()),
})


FORMULA_SYMPY_VERIFY = Profile(
    "formula-sympy-verify-v1",
    "sympy-formula-verify",
    "1.14.0",
    {
        **STRUCTURE.options,
        "profile": "formula-sympy-verify-v1",
        "formulas": True,
        "formulaVerification": "formula-sympy-verify-v1",
        "formulaMaxBytes": MAX_LATEX_BYTES,
        "formulaMaxDepth": MAX_BRACE_DEPTH,
        "formulaTimeoutMs": MAX_PARSE_MS,
        "network": False,
    },
)


# Optional GPU VLM-OCR profile descriptors: inactive until local weights are staged and qualified.
PADDLEOCR_VL = Profile(
    "paddleocr-vl-v1",
    "paddleocr-vl",
    "0.9-unqualified",
    {
        "parser": "paddleocr-vl",
        "profile": "paddleocr-vl-v1",
        "ocr": True,
        "gpu": True,
        "requiresLocalWeights": True,
        "network": False,
        "tables": True,
        "formulas": True,
    },
)


OLMOCR2_MATH = Profile(
    "olmocr2-math-v1",
    "olmocr2-math",
    "2.0-unqualified",
    {
        "parser": "olmocr2-math",
        "profile": "olmocr2-math-v1",
        "ocr": True,
        "gpu": True,
        "requiresLocalWeights": True,
        "network": False,
        "formulas": True,
        "formulaVerification": "formula-sympy-verify-v1",
    },
)


def pdf_profile(model_root=PDF_ROOT / "models", structured: bool = False, verify_formulas: bool = False) -> Profile:
    from functools import partial
    from .parsers.pdf.engine import parse
    from .parsers.pdf.qualification import verify_dependencies, verify_models

    verify_dependencies()
    verify_models(model_root)
    if structured or verify_formulas:
        from .structure.qualification import verify
        verify()
    profile = FORMULA_SYMPY_VERIFY if verify_formulas else STRUCTURE if structured else DOCLING
    return replace(
        profile,
        parse=partial(
            parse,
            model_root=model_root,
            structured=structured or verify_formulas,
            verify_formulas=verify_formulas,
        ),
        capabilities=("parser.text", "parser.images"),
    )


class ProfileRegistry:
    """Explicit, host-controlled registry of qualified worker profiles (no auto-discovery)."""

    def __init__(self, initial: Mapping[str, Profile] | None = None, *, frozen: bool = False) -> None:
        self._profiles: dict[str, Profile] = {}
        self._frozen = False
        if initial is not None:
            for key, profile in initial.items():
                if not isinstance(profile, Profile):
                    raise TypeError("ProfileRegistry entries must be Profile instances")
                if key != profile.id:
                    raise ValueError(f"Profile key {key!r} does not match profile.id {profile.id!r}")
                self._profiles[key] = profile
        self._frozen = bool(frozen)

    @property
    def frozen(self) -> bool:
        return self._frozen

    def register(self, profile: Profile, *, replace: bool = False) -> "ProfileRegistry":
        if self._frozen:
            raise RuntimeError("ProfileRegistry is frozen")
        if not isinstance(profile, Profile):
            raise TypeError("profile must be a Profile instance")
        if not isinstance(profile.id, str) or not profile.id.strip():
            raise ValueError("profile.id must be a non-empty string")
        if not replace and profile.id in self._profiles:
            raise ValueError(f"Profile already registered: {profile.id}")
        self._profiles[profile.id] = profile
        return self

    def freeze(self) -> "ProfileRegistry":
        self._frozen = True
        return self

    def lookup(self, id: str, signature: dict[str, Any]) -> Profile:
        return lookup(id, signature, self._profiles)

    def get(self, id: str, default: Profile | None = None) -> Profile | None:
        return self._profiles.get(id, default)

    def values(self) -> tuple[Profile, ...]:
        return tuple(self._profiles.values())

    def keys(self) -> tuple[str, ...]:
        return tuple(self._profiles.keys())

    def items(self) -> tuple[tuple[str, Profile], ...]:
        return tuple(self._profiles.items())

    def to_dict(self) -> dict[str, Profile]:
        return dict(self._profiles)

    def __contains__(self, id: object) -> bool:
        return id in self._profiles

    def __len__(self) -> int:
        return len(self._profiles)

    def __iter__(self) -> Iterator[str]:
        return iter(self._profiles)


PROFILES = {DOCLING.id: pdf_profile() if pdf_ready() else DOCLING}
PROFILES[STRUCTURE.id] = pdf_profile(structured=True) if pdf_ready() and structure_ready() else STRUCTURE
PROFILES[FORMULA_SYMPY_VERIFY.id] = (
    pdf_profile(structured=True, verify_formulas=True)
    if pdf_ready() and structure_ready()
    else FORMULA_SYMPY_VERIFY
)
PROFILES[PADDLEOCR_VL.id] = PADDLEOCR_VL
PROFILES[OLMOCR2_MATH.id] = OLMOCR2_MATH

# OCR is a separate exact profile; the text profile above always keeps OCR off.
for _language in ("eng", "rus"):
    _profile = ocr_profile(_language)
    PROFILES[_profile.id] = _profile


def default_registry(*, frozen: bool = False) -> ProfileRegistry:
    """Create an explicit ProfileRegistry populated with built-in profiles."""
    return ProfileRegistry(PROFILES, frozen=frozen)


def lookup(id: str, signature: dict, profiles: Mapping[str, Profile] | ProfileRegistry) -> Profile:
    if isinstance(profiles, ProfileRegistry):
        return profiles.lookup(id, signature)
    profile = profiles.get(id)
    if profile is None:
        raise Refusal("unsupported_profile")
    if signature != profile.signature:
        raise Refusal("profile_mismatch")
    if profile.parse is None:
        raise Refusal("profile_not_qualified", "unavailable")
    return profile
