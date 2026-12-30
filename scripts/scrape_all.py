#!/usr/bin/env python3
"""Aggregate outage data from all Victorian DNSP sources.

Runs each per-distributor adapter independently; one source failing does not
prevent the others from being written. Writes the merged result to
docs/data/outages.json in the shape consumed by docs/assets/app.js.
"""
from __future__ import annotations

import sys
import traceback

from common import log, write_outages
from sources import powercor, jemena, ausnet, unitedenergy

ADAPTERS = [
    ("powercor", powercor.fetch),
    ("jemena", jemena.fetch),
    ("ausnet", ausnet.fetch),
    ("unitedenergy", unitedenergy.fetch),
]

# What each feed covers and where a visitor can check it themselves. Used in
# the "sources" block of outages.json when a feed cannot be read.
SOURCE_INFO = {
    "powercor": ("Powercor and CitiPower", "https://www.powercor.com.au/power-outages-and-emergencies/live-outage-map/"),
    "jemena": ("Jemena", "https://poweroutages.jemena.com.au/"),
    "ausnet": ("AusNet", "https://www.outagetracker.com.au/"),
    "unitedenergy": ("United Energy", "https://www.unitedenergy.com.au/outage-map/"),
}


def main() -> int:
    all_records: list[dict] = []
    failures: list[str] = []
    sources: dict[str, dict] = {}

    for name, fetch in ADAPTERS:
        label, page = SOURCE_INFO.get(name, (name, ""))
        try:
            recs = fetch() or []
            all_records.extend(recs)
            sources[name] = {"label": label, "page": page, "ok": True, "count": len(recs)}
            log("scrape_all", f"{name}: {len(recs)} records")
        except Exception as e:  # noqa: BLE001 - we want broad isolation per source
            failures.append(name)
            sources[name] = {"label": label, "page": page, "ok": False, "count": 0, "error": str(e)[:200]}
            log("scrape_all", f"{name} FAILED: {e}")
            traceback.print_exc(file=sys.stderr)

    # Dedupe defensively by id (shouldn't collide across sources due to prefixes).
    seen: set[str] = set()
    unique: list[dict] = []
    for r in all_records:
        rid = r.get("id")
        if not rid or rid in seen:
            continue
        seen.add(rid)
        unique.append(r)

    write_outages(unique, sources=sources)
    log("scrape_all", f"total {len(unique)} records across {len(ADAPTERS) - len(failures)}/{len(ADAPTERS)} sources")

    # Exit non-zero only if EVERY source failed - partial success is still useful.
    if failures and len(failures) == len(ADAPTERS):
        log("scrape_all", "all sources failed; exiting 1")
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
