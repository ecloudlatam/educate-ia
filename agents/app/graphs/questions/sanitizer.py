from __future__ import annotations

import re

EDITORIAL_PATTERNS = [
    re.compile(r"\bISBN\b", re.IGNORECASE),
    re.compile(r"derechos\s+reservados", re.IGNORECASE),
    re.compile(r"prohibida\s+(?:la|su)\s+reproducci[óo]n", re.IGNORECASE),
    re.compile(r"portafolio\s+mentor", re.IGNORECASE),
    re.compile(r"maya\s+ediciones", re.IGNORECASE),
    re.compile(r"conoce\s+tu\s+libro", re.IGNORECASE),
    re.compile(r"c[óo]mo\s+(?:es|usar)\s+(?:este|tu)\s+libro", re.IGNORECASE),
    re.compile(r"p[áa]gina\s+de\s+entrada\s+de\s+bloque", re.IGNORECASE),
    re.compile(r"libros\s+de\s+texto\s+oficiales\s+con\s+respuestas", re.IGNORECASE),
    re.compile(r"soporte\s+t[ée]cnico\s+permanente\s+y\s+chatbot", re.IGNORECASE),
    re.compile(r"introducci[óo]n\s*/\s*preliminares", re.IGNORECASE),
]

EDITORIAL_TITLE_RE = re.compile(
    r"^(?:introducci[óo]n\s*/\s*preliminares|preliminares|portada|contraportada|cr[ée]ditos?|"
    r"derechos\s+reservados|copyright|isbn\b|ficha\s+t[ée]cnica|equipo\s+editorial|"
    r"presentaci[óo]n(?:\s+editorial)?|pr[óo]logo|prefacio|[íi]ndice(?:\s+general|\s+de\s+contenidos?)?|"
    r"tabla\s+de\s+contenidos?|contenidos?|sumario|conoce\s+tu\s+libro|c[óo]mo\s+(?:es|usar)\s+(?:este|tu)\s+libro|"
    r"estructura\s+del\s+(?:libro|texto)|organizaci[óo]n\s+del\s+(?:libro|texto)|portafolio\s+mentor|"
    r"p[áa]gina\s+de\s+entrada\s+de\s+bloque|apertura\s+de\s+unidad|bibliograf[íi]a|referencias\s+bibliogr[áa]ficas)$",
    re.IGNORECASE,
)


def single_line(text: str, max_chars: int) -> str:
    cleaned = re.sub(r"\s+", " ", (text or "").strip())
    if len(cleaned) > max_chars:
        return cleaned[: max_chars - 1].rstrip() + "…"
    return cleaned


def is_editorial_block(block: str) -> bool:
    for pattern in EDITORIAL_PATTERNS:
        if pattern.search(block):
            return True
    lines = [line.strip() for line in block.splitlines() if line.strip()]
    if len(lines) >= 5:
        toc_lines = sum(
            1
            for line in lines
            if re.search(
                r"(?:\.{3,}\s*\d{1,4}\s*$|^(?:unidad|cap[íi]tulo|bloque|m[óo]dulo|tema)\b.+\s+\d{1,4}\s*$)",
                line,
                re.IGNORECASE,
            )
        )
        if toc_lines >= 4 and (toc_lines / len(lines)) >= 0.4:
            return True
    return False


def clean_and_sample_excerpt(raw_excerpt: str, max_chars: int = 52000) -> tuple[str, int]:
    """Descarta bloques editoriales/preliminares cuando existe contenido académico y muestrea equilibradamente."""
    text = (raw_excerpt or "").strip()
    if not text:
        return "", 0

    blocks = [b.strip() for b in re.split(r"(?=\[Página\s+\d+)", text) if b.strip()]
    removed = 0
    if len(blocks) > 1:
        kept = [b for b in blocks if not is_editorial_block(b)]
        if kept:
            removed = len(blocks) - len(kept)
            blocks = kept

    joined = "\n\n".join(blocks)
    if len(joined) <= max_chars or len(blocks) <= 2:
        return joined[:max_chars], removed

    avg_len = max(400, max_chars // min(len(blocks), 24))
    target = max(4, max_chars // avg_len)
    step = max(1.0, len(blocks) / target)
    sampled: list[str] = []
    seen: set[int] = set()
    for i in range(target):
        idx = min(len(blocks) - 1, int(i * step))
        if idx in seen:
            continue
        seen.add(idx)
        sampled.append(blocks[idx])
    return "\n\n".join(sampled)[:max_chars], removed
