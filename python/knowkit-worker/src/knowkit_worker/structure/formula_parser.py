"""Recursive-descent LaTeX math AST parser constructing SymPy expressions safely."""

from __future__ import annotations

from collections.abc import Iterator, Mapping
from contextlib import contextmanager
from dataclasses import dataclass
from functools import lru_cache
import time
from typing import TYPE_CHECKING, Any, Callable

from .formula_lexer import _ParseSyntaxError, _ParseTimeout, _ParseTooDeep, _Token
from .formula_limits import MAX_BRACE_DEPTH

if TYPE_CHECKING:
    from sympy.core.expr import Expr

_GREEK_LETTERS = frozenset({
    "alpha", "beta", "gamma", "delta", "epsilon", "varepsilon", "zeta", "eta",
    "theta", "vartheta", "iota", "kappa", "lambda", "mu", "nu", "xi",
    "rho", "varrho", "sigma", "varsigma", "tau", "upsilon", "phi", "varphi",
    "chi", "psi", "omega",
    "Gamma", "Delta", "Theta", "Lambda", "Xi", "Pi", "Sigma", "Upsilon",
    "Phi", "Psi", "Omega",
})

_TEXT_WRAPPERS = frozenset({
    "text",
    "mathrm",
    "mathbf",
    "mathit",
    "mathsf",
    "mathcal",
    "operatorname",
})


@dataclass(frozen=True)
class _SympyBindings:
    sympy: Any
    functions: Mapping[str, Callable[..., Any]]
    constants: Mapping[str, Any]
    relations: Mapping[str, Callable[..., Any]]


@lru_cache(maxsize=1)
def _load_sympy_bindings() -> _SympyBindings:
    import sympy as sympy_mod

    return _SympyBindings(
        sympy=sympy_mod,
        functions={
            "sin": sympy_mod.sin,
            "cos": sympy_mod.cos,
            "tan": sympy_mod.tan,
            "cot": sympy_mod.cot,
            "sec": sympy_mod.sec,
            "csc": sympy_mod.csc,
            "arcsin": sympy_mod.asin,
            "arccos": sympy_mod.acos,
            "arctan": sympy_mod.atan,
            "sinh": sympy_mod.sinh,
            "cosh": sympy_mod.cosh,
            "tanh": sympy_mod.tanh,
            "log": sympy_mod.log,
            "ln": sympy_mod.log,
            "exp": sympy_mod.exp,
            "sqrt": sympy_mod.sqrt,
            "abs": sympy_mod.Abs,
        },
        constants={
            "pi": sympy_mod.pi,
            "infty": sympy_mod.oo,
        },
        relations={
            "=": sympy_mod.Eq,
            "neq": sympy_mod.Ne,
            "ne": sympy_mod.Ne,
            "<": sympy_mod.Lt,
            "le": sympy_mod.Le,
            "leq": sympy_mod.Le,
            ">": sympy_mod.Gt,
            "ge": sympy_mod.Ge,
            "geq": sympy_mod.Ge,
        },
    )


class _LatexParser:
    def __init__(
        self,
        tokens: list[_Token],
        deadline: float,
        bindings: _SympyBindings | None = None,
    ) -> None:
        resolved = bindings if bindings is not None else _load_sympy_bindings()
        self._tokens = tokens
        self._pos = 0
        self._deadline = deadline
        self._bindings = resolved
        self._sympy = resolved.sympy
        self._depth = 0

    @contextmanager
    def _depth_guard(self) -> Iterator[None]:
        self._depth += 1
        if self._depth > MAX_BRACE_DEPTH:
            self._depth -= 1
            raise _ParseTooDeep()
        try:
            yield
        finally:
            self._depth -= 1

    def _check_deadline(self) -> None:
        if time.monotonic() >= self._deadline:
            raise _ParseTimeout()

    def _peek(self) -> _Token:
        self._check_deadline()
        return self._tokens[self._pos]

    def _consume(self, kind: str | None = None, value: str | None = None) -> _Token:
        tok = self._peek()
        if kind is not None and tok.kind != kind:
            raise _ParseSyntaxError(f"expected_{kind}_got_{tok.kind}")
        if value is not None and tok.value != value:
            raise _ParseSyntaxError(f"expected_{value}_got_{tok.value}")
        self._pos += 1
        return tok

    def parse(self) -> Expr:
        expr = self._parse_relation()
        if self._peek().kind != "EOF":
            raise _ParseSyntaxError("trailing_tokens")
        return expr

    def _parse_relation(self) -> Expr:
        relations = self._bindings.relations
        lhs = self._parse_add()
        tok = self._peek()
        if tok.kind == "OP" and tok.value in ("=", "<", ">"):
            op = self._consume().value
            rhs = self._parse_add()
            return relations[op](lhs, rhs, evaluate=False)
        if tok.kind == "CMD" and tok.value in relations:
            cmd = self._consume().value
            rhs = self._parse_add()
            return relations[cmd](lhs, rhs, evaluate=False)
        return lhs

    def _parse_add(self) -> Expr:
        sympy = self._sympy
        left = self._parse_mul()
        while True:
            tok = self._peek()
            if tok.kind == "OP" and tok.value in ("+", "-"):
                op = self._consume().value
                right = self._parse_mul()
                if op == "+":
                    left = sympy.Add(left, right, evaluate=False)
                else:
                    left = sympy.Add(left, sympy.Mul(-1, right, evaluate=False), evaluate=False)
            elif tok.kind == "CMD" and tok.value in ("pm", "mp"):
                self._consume()
                right = self._parse_mul()
                left = sympy.Add(left, right, evaluate=False)
            else:
                break
        return left

    def _can_start_implicit_mul(self, tok: _Token) -> bool:
        if tok.kind in ("NUM", "IDENT", "LPAREN", "LBRACE"):
            return True
        if tok.kind == "CMD":
            return (
                tok.value in _GREEK_LETTERS
                or tok.value in self._bindings.functions
                or tok.value in self._bindings.constants
                or tok.value in _TEXT_WRAPPERS
                or tok.value in ("frac", "dfrac", "tfrac", "sum", "prod", "int")
            )
        return False

    def _parse_mul(self) -> Expr:
        sympy = self._sympy
        factors = [self._parse_unary()]
        while True:
            tok = self._peek()
            if tok.kind == "OP" and tok.value == "*":
                self._consume()
                factors.append(self._parse_unary())
            elif tok.kind == "OP" and tok.value == "/":
                self._consume()
                denom = self._parse_unary()
                factors[-1] = sympy.Mul(factors[-1], sympy.Pow(denom, -1, evaluate=False), evaluate=False)
            elif tok.kind == "CMD" and tok.value in ("cdot", "times"):
                self._consume()
                factors.append(self._parse_unary())
            elif tok.kind == "CMD" and tok.value == "div":
                self._consume()
                denom = self._parse_unary()
                factors[-1] = sympy.Mul(factors[-1], sympy.Pow(denom, -1, evaluate=False), evaluate=False)
            elif self._can_start_implicit_mul(tok):
                factors.append(self._parse_unary())
            else:
                break
        if len(factors) == 1:
            return factors[0]
        return sympy.Mul(*factors, evaluate=False)

    def _parse_unary(self) -> Expr:
        sympy = self._sympy
        tok = self._peek()
        if tok.kind == "OP" and tok.value in ("+", "-"):
            op = self._consume().value
            with self._depth_guard():
                operand = self._parse_unary()
            if op == "+":
                return operand
            return sympy.Mul(-1, operand, evaluate=False)
        return self._parse_postfix()

    def _parse_postfix(self) -> Expr:
        sympy = self._sympy
        base = self._parse_atom()
        while True:
            tok = self._peek()
            if tok.kind == "CARET":
                self._consume()
                exp = self._parse_script_arg()
                base = sympy.Pow(base, exp, evaluate=False)
            elif tok.kind == "UNDER":
                self._consume()
                sub = self._parse_script_arg()
                if isinstance(base, sympy.Symbol):
                    base = sympy.Symbol(f"{base.name}_{sub}")
                else:
                    raise _ParseSyntaxError("invalid_subscript_target")
            elif tok.kind == "OP" and tok.value == "!":
                self._consume()
                base = sympy.factorial(base, evaluate=False)
            else:
                break
        return base

    def _parse_script_arg(self) -> Expr:
        sympy = self._sympy
        tok = self._peek()
        if tok.kind == "LBRACE":
            return self._parse_braced_expr()
        if tok.kind == "NUM":
            num = self._consume().value
            return sympy.Integer(int(num)) if "." not in num else sympy.Float(num)
        if tok.kind == "IDENT":
            return sympy.Symbol(self._consume().value)
        if tok.kind == "CMD" and (tok.value in _GREEK_LETTERS or tok.value in self._bindings.constants):
            return self._parse_atom()
        raise _ParseSyntaxError("invalid_script_argument")

    def _parse_braced_expr(self) -> Expr:
        self._consume("LBRACE")
        if self._peek().kind == "RBRACE":
            raise _ParseSyntaxError("empty_braces")
        with self._depth_guard():
            expr = self._parse_relation()
        self._consume("RBRACE")
        return expr

    def _parse_atom(self) -> Expr:
        sympy = self._sympy
        tok = self._peek()
        if tok.kind == "NUM":
            self._consume()
            return sympy.Integer(int(tok.value)) if "." not in tok.value else sympy.Float(tok.value)
        if tok.kind == "IDENT":
            self._consume()
            return sympy.Symbol(tok.value)
        if tok.kind == "LBRACE":
            return self._parse_braced_expr()
        if tok.kind == "LPAREN":
            self._consume("LPAREN")
            if self._peek().kind == "RPAREN":
                raise _ParseSyntaxError("empty_parens")
            with self._depth_guard():
                expr = self._parse_relation()
            self._consume("RPAREN")
            return expr
        if tok.kind == "LBRACK":
            self._consume("LBRACK")
            if self._peek().kind == "RBRACK":
                raise _ParseSyntaxError("empty_brackets")
            with self._depth_guard():
                expr = self._parse_relation()
            self._consume("RBRACK")
            return expr
        if tok.kind == "BAR":
            self._consume("BAR")
            with self._depth_guard():
                expr = self._parse_add()
            self._consume("BAR")
            return sympy.Abs(expr, evaluate=False)
        if tok.kind == "CMD":
            return self._parse_command()
        raise _ParseSyntaxError(f"unexpected_token:{tok.kind}")

    def _parse_command(self) -> Expr:
        sympy = self._sympy
        cmd = self._consume("CMD").value
        if cmd in self._bindings.constants:
            return self._bindings.constants[cmd]
        if cmd in _GREEK_LETTERS:
            return sympy.Symbol(cmd)
        if cmd in ("frac", "dfrac", "tfrac"):
            num = self._parse_braced_expr()
            den = self._parse_braced_expr()
            return sympy.Mul(num, sympy.Pow(den, -1, evaluate=False), evaluate=False)
        if cmd == "sqrt":
            root_order: Expr | None = None
            if self._peek().kind == "LBRACK":
                self._consume("LBRACK")
                with self._depth_guard():
                    root_order = self._parse_add()
                self._consume("RBRACK")
            arg = self._parse_braced_expr()
            if root_order is not None:
                return sympy.Pow(arg, sympy.Pow(root_order, -1, evaluate=False), evaluate=False)
            return sympy.sqrt(arg, evaluate=False)
        if cmd in self._bindings.functions:
            fn = self._bindings.functions[cmd]
            if self._peek().kind == "LPAREN":
                self._consume("LPAREN")
                with self._depth_guard():
                    arg = self._parse_add()
                self._consume("RPAREN")
            elif self._peek().kind == "LBRACE":
                arg = self._parse_braced_expr()
            else:
                with self._depth_guard():
                    arg = self._parse_postfix()
            return fn(arg, evaluate=False)
        if cmd in _TEXT_WRAPPERS:
            return self._parse_text_symbol()
        if cmd in ("sum", "prod", "int"):
            return self._parse_big_operator(cmd)
        raise _ParseSyntaxError(f"disallowed_command:{cmd}")

    def _parse_text_symbol(self) -> Expr:
        sympy = self._sympy
        self._consume("LBRACE")
        parts: list[str] = []
        while self._peek().kind != "RBRACE":
            tok = self._peek()
            if tok.kind in ("IDENT", "NUM"):
                parts.append(self._consume().value)
            else:
                raise _ParseSyntaxError("invalid_text_content")
        self._consume("RBRACE")
        if not parts:
            raise _ParseSyntaxError("empty_text")
        return sympy.Symbol("".join(parts))

    def _parse_big_operator(self, cmd: str) -> Expr:
        sympy = self._sympy
        lower: Expr | None = None
        upper: Expr | None = None
        for _ in range(2):
            if self._peek().kind == "UNDER":
                self._consume()
                lower = self._parse_script_arg()
            elif self._peek().kind == "CARET":
                self._consume()
                upper = self._parse_script_arg()
        with self._depth_guard():
            body = self._parse_mul()
        if cmd == "int":
            return (
                sympy.Integral(body, sympy.Symbol("x"))
                if lower is None or upper is None
                else sympy.Integral(body, (sympy.Symbol("x"), lower, upper))
            )
        var = sympy.Symbol("i")
        if isinstance(lower, sympy.Eq) and isinstance(lower.lhs, sympy.Symbol):
            var = lower.lhs
            lower = lower.rhs
        bounds = (
            var,
            lower if lower is not None else sympy.Integer(0),
            upper if upper is not None else sympy.Symbol("n"),
        )
        if cmd == "sum":
            return sympy.Sum(body, bounds)
        return sympy.Product(body, bounds)
