"""Formula validation limits, kept free of heavy imports.

Profiles publish these limits in their signatures. Importing them from formula_verify
would load SymPy for every profile, including runtimes that never verify formulas.
"""

MAX_LATEX_BYTES = 4096
MAX_BRACE_DEPTH = 32
MAX_PARSE_MS = 200
