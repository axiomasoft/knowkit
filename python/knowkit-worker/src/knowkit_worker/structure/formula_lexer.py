"""Lexer and delimiter-depth validator for offline LaTeX formula AST verification."""

from __future__ import annotations

from dataclasses import dataclass
import time

from .formula_limits import MAX_BRACE_DEPTH

_MAX_TOKENS = 1024

_SPACING_COMMANDS = frozenset({
    "quad",
    "qquad",
    "displaystyle",
    "textstyle",
    "scriptstyle",
    "limits",
    "nolimits",
})

_SINGLE_TOKENS: dict[str, str] = {
    "{": "LBRACE",
    "}": "RBRACE",
    "(": "LPAREN",
    ")": "RPAREN",
    "[": "LBRACK",
    "]": "RBRACK",
    "^": "CARET",
    "_": "UNDER",
    ",": "COMMA",
    "|": "BAR",
}

_OPEN_PAIRS: dict[str, str] = {"{": "}", "(": ")", "[": "]"}
_CLOSE_PAIRS: dict[str, str] = {"}": "{", ")": "(", "]": "["}


class _ParseTimeout(Exception):
    pass


class _ParseTooDeep(Exception):
    pass


class _ParseSyntaxError(Exception):
    pass


@dataclass(frozen=True)
class _Token:
    kind: str  # NUM, IDENT, CMD, OP, LBRACE, RBRACE, LPAREN, RPAREN, LBRACK, RBRACK, CARET, UNDER, COMMA, BAR, EOF
    value: str


def _strip_outer_math_delimiters(text: str) -> str:
    s = text.strip()
    if s.startswith("$$") and s.endswith("$$") and len(s) >= 4:
        return s[2:-2].strip()
    if s.startswith("$") and s.endswith("$") and len(s) >= 2:
        return s[1:-1].strip()
    if s.startswith(r"\[") and s.endswith(r"\]") and len(s) >= 4:
        return s[2:-2].strip()
    if s.startswith(r"\(") and s.endswith(r"\)") and len(s) >= 4:
        return s[2:-2].strip()
    return s


def _skip_delim_after_left_right(text: str, pos: int) -> int:
    """Advance past optional whitespace and the single delimiter token following \\left or \\right."""
    n = len(text)
    while pos < n and text[pos].isspace():
        pos += 1
    if pos < n and text[pos] == "\\" and pos + 1 < n and text[pos + 1] in "{}()[]|":
        return pos + 2
    if pos < n and text[pos] in "()[]|.":
        return pos + 1
    return pos


def _check_brace_depth(text: str) -> str | None:
    """Validate nesting depth <= MAX_BRACE_DEPTH and balanced delimiters before parsing."""
    depth = 0
    stack: list[str] = []
    i = 0
    n = len(text)
    while i < n:
        ch = text[i]
        if ch == "\\":
            if i + 1 < n and text[i + 1] in "{}()[]|":
                i += 2
                continue
            if text.startswith(r"\left", i) and (i + 5 == n or not text[i + 5].isalpha()):
                depth += 1
                if depth > MAX_BRACE_DEPTH:
                    return "formula_too_deep"
                stack.append("left")
                i = _skip_delim_after_left_right(text, i + 5)
                continue
            if text.startswith(r"\right", i) and (i + 6 == n or not text[i + 6].isalpha()):
                if not stack or stack[-1] != "left":
                    return "formula_ast_invalid"
                stack.pop()
                depth -= 1
                i = _skip_delim_after_left_right(text, i + 6)
                continue
            i += 1
            continue
        if ch in _OPEN_PAIRS:
            depth += 1
            if depth > MAX_BRACE_DEPTH:
                return "formula_too_deep"
            stack.append(ch)
        elif ch in _CLOSE_PAIRS:
            if not stack or stack[-1] != _CLOSE_PAIRS[ch]:
                return "formula_ast_invalid"
            stack.pop()
            depth -= 1
        i += 1
    if stack:
        return "formula_ast_invalid"
    return None


def _tokenize(text: str, deadline: float) -> list[_Token]:
    tokens: list[_Token] = []
    i = 0
    n = len(text)
    while i < n:
        if time.monotonic() >= deadline:
            raise _ParseTimeout()
        if len(tokens) >= _MAX_TOKENS:
            raise _ParseSyntaxError("token_limit")
        ch = text[i]
        if ch.isspace():
            i += 1
            continue
        if ch == "\\":
            if i + 1 >= n:
                raise _ParseSyntaxError("dangling_backslash")
            nxt = text[i + 1]
            if nxt in (",", ";", ":", "!", " "):
                i += 2
                continue
            if nxt in ("{", "}"):
                tokens.append(_Token("LBRACE" if nxt == "{" else "RBRACE", nxt))
                i += 2
                continue
            if nxt == "|":
                tokens.append(_Token("BAR", "|"))
                i += 2
                continue
            j = i + 1
            while j < n and text[j].isalpha():
                j += 1
            if j == i + 1:
                raise _ParseSyntaxError("unknown_escape")
            cmd = text[i + 1 : j]
            i = j
            if cmd in _SPACING_COMMANDS:
                continue
            if cmd in ("left", "right"):
                # Skip the delimiter token right after \left / \right when it's '.'
                while i < n and text[i].isspace():
                    i += 1
                if i < n and text[i] == ".":
                    i += 1
                continue
            tokens.append(_Token("CMD", cmd))
            continue
        if ch.isdigit() or (ch == "." and i + 1 < n and text[i + 1].isdigit()):
            j = i
            has_dot = False
            while j < n and (text[j].isdigit() or (text[j] == "." and not has_dot)):
                if text[j] == ".":
                    has_dot = True
                j += 1
            tokens.append(_Token("NUM", text[i:j]))
            i = j
            continue
        if ch.isalpha():
            tokens.append(_Token("IDENT", ch))
            i += 1
            continue
        token_kind = _SINGLE_TOKENS.get(ch)
        if token_kind is not None:
            tokens.append(_Token(token_kind, ch))
            i += 1
            continue
        if ch in "+-*/=<>!":
            tokens.append(_Token("OP", ch))
            i += 1
            continue
        raise _ParseSyntaxError(f"unexpected_char:{ch}")
    tokens.append(_Token("EOF", ""))
    return tokens
