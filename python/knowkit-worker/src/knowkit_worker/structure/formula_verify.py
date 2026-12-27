"""Offline deterministic LaTeX formula AST validator backed by SymPy constructors.

Never invokes dynamic code evaluation or untrusted string-to-expression coercion.
Enforces strict byte length, delimiter nesting depth, token/macro allowlist,
and monotonic wall-clock parsing timeout before and during AST construction.
"""

from __future__ import annotations

from dataclasses import dataclass
import re
import time

from .formula_lexer import (
    _ParseSyntaxError,
    _ParseTimeout,
    _ParseTooDeep,
    _Token,
    _check_brace_depth,
    _strip_outer_math_delimiters,
    _tokenize,
)
from .formula_limits import MAX_BRACE_DEPTH, MAX_LATEX_BYTES, MAX_PARSE_MS
from .formula_parser import _LatexParser, _SympyBindings, _load_sympy_bindings

_DANGEROUS_PATTERNS = (
    re.compile(
        r"__(?:import|builtins|class|subclasses|bases|mro|globals|dict|code|reduce|getattribute)__",
        re.IGNORECASE,
    ),
    re.compile(
        r"\\(?:write18|write|immediate|openout|openin|read|input|include|catcode|def|edef|gdef|xdef|let|csname|endcsname|expandafter|special|verbatiminput|lstinputlisting|ShellEscape|url|href)\b"
    ),
)

__all__ = [
    "MAX_BRACE_DEPTH",
    "MAX_LATEX_BYTES",
    "MAX_PARSE_MS",
    "FormulaVerifyResult",
    "verify_latex_formula",
]


@dataclass(frozen=True)
class FormulaVerifyResult:
    valid: bool
    canonical_latex: str | None
    diagnostic_code: str | None


def verify_latex_formula(latex: str, *, timeout_ms: int = MAX_PARSE_MS) -> FormulaVerifyResult:
    """Validate and canonicalize a LaTeX math formula without dynamic evaluation."""
    if not isinstance(latex, str) or timeout_ms <= 0:
        return FormulaVerifyResult(False, None, "formula_ast_invalid")
    if len(latex.encode("utf-8")) > MAX_LATEX_BYTES:
        return FormulaVerifyResult(False, None, "formula_too_long")
    if "\x00" in latex or "\ufffd" in latex:
        return FormulaVerifyResult(False, None, "formula_ast_invalid")
    for pattern in _DANGEROUS_PATTERNS:
        if pattern.search(latex):
            return FormulaVerifyResult(False, None, "formula_ast_invalid")

    stripped = _strip_outer_math_delimiters(latex)
    if not stripped:
        return FormulaVerifyResult(False, None, "formula_ast_invalid")

    depth_error = _check_brace_depth(stripped)
    if depth_error is not None:
        return FormulaVerifyResult(False, None, depth_error)

    bindings = _load_sympy_bindings()
    deadline = time.monotonic() + (timeout_ms / 1000.0)
    try:
        tokens = _tokenize(stripped, deadline)
        expr = _LatexParser(tokens, deadline, bindings).parse()
        if time.monotonic() >= deadline:
            return FormulaVerifyResult(False, None, "formula_timeout")
        canonical_latex = bindings.sympy.latex(expr)
    except _ParseTimeout:
        return FormulaVerifyResult(False, None, "formula_timeout")
    except _ParseTooDeep:
        return FormulaVerifyResult(False, None, "formula_too_deep")
    except (_ParseSyntaxError, ValueError, TypeError, RecursionError):
        return FormulaVerifyResult(False, None, "formula_ast_invalid")

    return FormulaVerifyResult(True, canonical_latex, None)
