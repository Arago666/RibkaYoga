"""Prepare a local artwork batch against the current catalog snapshot."""

import argparse
from collections import Counter, defaultdict
import json
from math import dist
from pathlib import Path
import re
import sqlite3
import sys
import unicodedata

from ink import drawing
from legacy_details import correct_legacy
from rig import fit_pose

ROOT = Path(__file__).resolve().parents[3]
OLD_GEOMETRY = ROOT / "resources/imports/thin-catalog-20261115"
sys.path.insert(0, str(OLD_GEOMETRY))
from geometry import PRIOR, sample  # noqa: E402
from prepare import reference_pose  # noqa: E402

SOURCE = ROOT / "resources/imports"
# These printed views lose the defining support or overlap when projected.
RETAIN_BASELINE_GEOMETRY = {21, 61, 97, 99}


def read(path):
    return json.loads(path.read_text(encoding="utf-8"))


def write(path, data):
    path.write_text(json.dumps(data, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")


def key(text):
    if not text:
        return ""
    folded = unicodedata.normalize("NFKD", text.casefold())
    return "".join(char for char in folded if char.isalpha() or char.isdigit())


def title_key(text):
    # Normalize spelling differences used across the supplied Russian references.
    if text:
        number = {"i": "1", "ii": "2", "iii": "3", "iv": "4"}
        text = re.sub(r"\s+([iIvV]{1,3})$", lambda match: number.get(match[1].lower(), match[0]), text.strip())
    return (
        key(text)
        .replace("шванасана", "сванасана")
        .replace("падангуштх", "падангушт")
    )


def document_index(entries):
    index = defaultdict(list)
    for item in entries:
        for value in {title_key(item["name"]), title_key(item.get("latin"))} - {""}:
            index[value].append(item)
    return index


def document_names(card, index):
    candidates = index.get(title_key(card["name"]), [])
    if not candidates:
        # Transliteration on inherited variations often names the base pose alone.
        # It cannot identify the depicted variation by itself.
        return []
    return sorted(candidates, key=lambda x: (x["source"] != "СЛОВАРЬ АСАН.pdf", x["page"]))


def editorial_fields(card, matches, geometry_reference=None, workbook_page=None):
    fields = {}
    if matches:
        main = matches[0]
        latin = next((entry["latin"] for entry in matches if entry.get("latin")), None)
        if latin and latin != card["sanskrit_latin"]:
            fields["sanskrit_latin"] = latin
        if re.fullmatch(r"[а-яёА-ЯЁ\s-]+(?:\s[IV]+|\s\d+)?", main["name"]):
            if title_key(main["name"]) != title_key(card["sanskrit_cyrillic"]) or not card["sanskrit_cyrillic"]:
                fields["sanskrit_cyrillic"] = main["name"]
        if not card["alternate_name"] and main.get("common"):
            fields["alternate_name"] = main["common"]
    references = [f"{entry['source']}, с. {entry['page']}" for entry in matches]
    page = geometry_reference["page"] if geometry_reference else workbook_page
    if page:
        references.append(f"Воркбук 2.pdf, с. {page}")
    if references:
        editorial = json.loads(card["editorial"] or "{}") or {}
        sources = "; ".join(dict.fromkeys(references + ([editorial["source"]] if editorial.get("source") else [])))
        editorial["source"] = sources[:2000]
        fields["editorial"] = editorial
    return fields


def apply_verified_name(card, override, previous_aliases, fields):
    if card["name"] != override["expected_name"]:
        raise ValueError(f"Title changed since reference review: {card['name']}")
    primary = override["name"]
    aliases = {}
    for alias in [*previous_aliases, *override["aliases"], card["name"].removesuffix(" (уточнить)")]:
        alias_key = key(alias)
        if alias_key and alias_key != key(primary):
            aliases.setdefault(alias_key, alias)
    return {
        **fields,
        "name": primary,
        "sanskrit_cyrillic": primary,
        "sanskrit_latin": override["latin"],
        "alternate_name": override["common"],
        "aliases": list(aliases.values()),
    }


def legacy_pose(index):
    original = PRIOR[index]
    arms = [sample(path) for path in original["arms"]]
    legs = [sample(path) for path in original["legs"]]
    torso = sample(original["torso"])
    dx, dy = torso[0][0] - torso[-1][0], torso[0][1] - torso[-1][1]
    frontal = abs(dx) < abs(dy) * 0.45 and dist(arms[0][-1], arms[1][-1]) > 55
    props = []
    for prop in original.get("props", []):
        # A wall may carry disconnected hatching. Keep each stroke independent.
        for path in re.findall(r"M[^M]+", prop.get("d", "")):
            points = sample(path)
            if path.rstrip().endswith(("Z", "z")) and points[-1] != points[0]:
                points.append(points[0])
            props.append({"points": points})
    return correct_legacy(index, {
        "head": original["head"][:2],
        "torso": torso,
        "arms": arms,
        "legs": legs,
        "front": frontal,
        "props": props,
    })


def baselines():
    originals = read(SOURCE / "figure-redraw-bold-20261105/manifest.json")["items"]
    named = read(SOURCE / "asana-icons-200-20261110/catalog.json")
    return {item["source_key"]: item for item in originals}, {
        f"ribka-icons-200-20261110:{item['slug']}": item for item in named
    }


def prepare(args):
    references = document_index(read(args.names)) if args.names else {}
    overrides = read(args.overrides) if args.overrides else {}
    workbook = {
        title_key(name): pose for name, pose in read(args.geometry).items()
        if pose["page"] not in RETAIN_BASELINE_GEOMETRY
    } if args.geometry else {}
    variants = {pose["importKey"]: pose for pose in read(args.geometry_extra).values()} if args.geometry_extra else {}
    workbook_pages = {
        title_key(entry["heading"]): entry["page"]
        for entry in read(args.workbook_index)["workbook"]["pose_pages"]
        if not entry.get("note")
    } if args.workbook_index else {}
    originals, named = baselines()
    records = []
    counts = Counter()
    args.output.mkdir(parents=True, exist_ok=True)
    # WAL may need a shared index even when the connection only performs SELECT.
    with sqlite3.connect(args.database.resolve().as_uri() + "?mode=rw", uri=True) as db:
        db.execute("PRAGMA query_only = ON")
        db.row_factory = sqlite3.Row
        cards = db.execute("SELECT * FROM catalog_asanas ORDER BY import_key, id").fetchall()
        aliases = defaultdict(list)
        for alias in db.execute("SELECT asana_id, name FROM catalog_asana_aliases ORDER BY id"):
            aliases[alias["asana_id"]].append(alias["name"])
    for card in cards:
        import_key = card["import_key"]
        original, entry = originals.get(import_key), named.get(import_key)
        override = overrides.get(card["id"])
        heading = override.get("workbook_heading", card["name"]) if override else card["name"]
        geometry_reference = variants.get(import_key) or workbook.get(title_key(heading))
        names = document_names(card, references)
        if override:
            names = [override, *names]
        if geometry_reference:
            pose = geometry_reference
            counts["workbook_geometry"] += 1
        elif original:
            pose = legacy_pose(original["index"])
            counts["source_sheet_geometry"] += 1
        elif entry:
            pose, _, _ = reference_pose(entry)
            counts["named_geometry"] += 1
        else:
            raise ValueError(f"Missing pose geometry for {card['name']}")
        fitted = fit_pose(pose)
        if names:
            counts["document_names"] += 1
        fields = editorial_fields(card, names, geometry_reference, workbook_pages.get(title_key(heading)))
        if override:
            fields = apply_verified_name(card, override, aliases[card["id"]], fields)
            sources = [f"{entry['source']}, с. {entry['page']}" for entry in override["additional_sources"]]
            fields["editorial"]["source"] = "; ".join(dict.fromkeys(sources + fields["editorial"]["source"].split("; ")))[:2000]
            counts["verified_titles"] += 1
        record = {
            "id": card["id"],
            "name": fields.get("name", card["name"]),
            "expected_revision": card["revision"],
            "expected_asset": card["current_image_asset_id"],
            "number": entry["number"] if entry else None,
            "original_index": original["index"] if original else None,
            "geometry_page": geometry_reference["page"] if geometry_reference else None,
            "fields": fields,
        }
        records.append(record)
        write(args.output / f"{card['id']}.json", drawing(card["id"], fitted))
        if args.inspection:
            write(args.output / f"{card['id']}.rig.json", fitted["inspection"])
    records.sort(key=lambda card: (card["original_index"] is None, card["original_index"] or card["number"]))
    write(args.output / "manifest.json", records)
    print(json.dumps({"cards": len(records), **counts}, ensure_ascii=False))


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("database", type=Path)
    parser.add_argument("output", type=Path)
    parser.add_argument("--names", type=Path)
    parser.add_argument("--overrides", type=Path)
    parser.add_argument("--geometry", type=Path)
    parser.add_argument("--geometry-extra", type=Path)
    parser.add_argument("--workbook-index", type=Path)
    parser.add_argument("--inspection", action="store_true")
    prepare(parser.parse_args())
