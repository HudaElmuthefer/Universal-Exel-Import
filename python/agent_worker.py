#!/usr/bin/env python3
"""Small dependency-free Python intelligence service used by the PHP backend.

It performs deterministic bilingual/fuzzy column matching. Laravel remains the
main application/API and falls back to its native PHP matcher if this worker is
not available, so the application never becomes dependent on Python uptime.
"""
from __future__ import annotations

import json
import re
import unicodedata
from difflib import SequenceMatcher
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from typing import Any

HOST = "127.0.0.1"
PORT = 8765

ARABIC_DIACRITICS = re.compile(r"[\u0617-\u061A\u064B-\u0652]")
NON_WORD = re.compile(r"[^\w\u0600-\u06FF]+", re.UNICODE)

SYNONYMS = {
    "nationalidnumber": ["الرقم الوطني", "رقم الهوية", "الهوية الوطنية", "رقم البطاقة", "national id", "id number", "nid"],
    "empid": ["رقم الموظف", "معرف الموظف", "رقم العامل", "الرقم الوظيفي", "employee id", "emp id", "empid"],
    "name1": ["الاسم الأول", "الاسم الاول", "الاسم", "first name", "given name", "name1", "name 1"],
    "name2": ["اسم الأب", "اسم الاب", "second name", "father name", "name2", "name 2"],
    "name3": ["اسم الجد", "third name", "grandfather name", "name3", "name 3"],
    "name4": ["اللقب", "الكنية", "fourth name", "family name", "surname", "name4", "name 4"],
    "basesalary": ["الراتب الاسمي", "الراتب", "راتب", "base salary", "salary", "basesalary"],
    "total": ["الصافي", "المجموع", "الإجمالي", "الاجمالي", "total", "net", "net pay"],
    "position": ["المنصب", "الوظيفة", "position", "job title"],
    "section": ["القسم", "الشعبة", "section", "department"],
    "programname": ["اسم البرنامج", "program name", "programname"],
    "programcode": ["رمز البرنامج", "كود البرنامج", "program code", "programcode"],
}


def normalize(value: Any) -> str:
    text = unicodedata.normalize("NFKC", str(value or "")).strip().lower()
    text = ARABIC_DIACRITICS.sub("", text)
    text = text.translate(str.maketrans({"أ": "ا", "إ": "ا", "آ": "ا", "ى": "ي", "ة": "ه"}))
    return " ".join(NON_WORD.sub(" ", text).split())


def compact(value: Any) -> str:
    return normalize(value).replace(" ", "")


def score(a: str, b: str) -> float:
    na, nb = normalize(a), normalize(b)
    ca, cb = compact(a), compact(b)
    if not na or not nb:
        return 0.0
    if na == nb:
        return 1.0
    if ca == cb:
        return 0.98
    return max(SequenceMatcher(None, na, nb).ratio(), SequenceMatcher(None, ca, cb).ratio())


def match_columns(source_columns: list[str], target_fields: list[dict[str, Any]]) -> list[dict[str, Any]]:
    targets = [str(item.get("name", "")) for item in target_fields if item.get("name")]
    compact_targets = {compact(t): t for t in targets}
    used: set[str] = set()
    out: list[dict[str, Any]] = []

    for column in source_columns:
        best_name = None
        best_score = 0.0
        reason = "no_confident_match"

        cc = compact(column)
        if cc in compact_targets:
            best_name, best_score, reason = compact_targets[cc], 0.98, "python_compact_match"
        else:
            for key, labels in SYNONYMS.items():
                if key not in compact_targets:
                    continue
                if any(score(column, label) >= 0.94 for label in labels):
                    best_name, best_score, reason = compact_targets[key], 0.92, "python_synonym_match"
                    break

        if best_name is None:
            for target in targets:
                s = score(column, target)
                if s > best_score:
                    best_name, best_score = target, s
            if best_score >= 0.72:
                reason = "python_fuzzy_match"
            else:
                best_name = None
                best_score = 0.0

        if best_name in used:
            best_name, best_score, reason = None, 0.0, "duplicate_target_avoided"
        if best_name:
            used.add(best_name)

        out.append({
            "excel_column": str(column),
            "target_field": best_name,
            "confidence": round(float(best_score), 2),
            "reason": reason,
            "transformation": None,
        })
    return out


class Handler(BaseHTTPRequestHandler):
    def _json(self, status: int, payload: dict[str, Any]) -> None:
        body = json.dumps(payload, ensure_ascii=False).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self) -> None:  # noqa: N802
        if self.path == "/health":
            self._json(200, {"ok": True, "service": "universal-import-python-worker"})
        else:
            self._json(404, {"ok": False, "error": "not_found"})

    def do_POST(self) -> None:  # noqa: N802
        if self.path != "/match-columns":
            self._json(404, {"ok": False, "error": "not_found"})
            return
        try:
            length = int(self.headers.get("Content-Length", "0"))
            payload = json.loads(self.rfile.read(length) or b"{}")
            result = match_columns(payload.get("source_columns", []), payload.get("target_fields", []))
            self._json(200, {"ok": True, "suggestions": result})
        except Exception as exc:  # keep worker errors isolated from PHP app
            self._json(400, {"ok": False, "error": str(exc)})

    def log_message(self, fmt: str, *args: Any) -> None:
        return


if __name__ == "__main__":
    print(f"Python worker listening on http://{HOST}:{PORT}")
    ThreadingHTTPServer((HOST, PORT), Handler).serve_forever()
