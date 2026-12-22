"""Regenerate the offline municipality CAP map from the pinned public Garda ZIP."""
import csv
import hashlib
import io
import json
import re
import sys
import zipfile
from collections import Counter, defaultdict
from pathlib import Path
from xml.etree import ElementTree

VERSION = "2026-12-18"
DIGEST = "527713cfb3870c13d0f36b72de66a355416e3cadb519aa2536859af0e7fb7216"
ISTAT_DIGEST = "83842076860450f7e482daecea6b7a769f5f93d0bf5b0d48802b44896d7a26d5"


def official_identities(workbook):
    namespace = {"x": "http://schemas.openxmlformats.org/spreadsheetml/2006/main"}
    with zipfile.ZipFile(workbook) as archive:
        shared = ["".join(cell.text or "" for cell in row.findall(".//x:t", namespace))
                  for row in ElementTree.fromstring(archive.read("xl/sharedStrings.xml"))]
        sheet = ElementTree.fromstring(archive.read("xl/worksheets/sheet1.xml"))
    records = []
    for row in sheet.findall("x:sheetData/x:row", namespace):
        fields = {}
        for cell in row.findall("x:c", namespace):
            field = cell.find("x:v", namespace)
            if field is not None:
                column = re.match(r"[A-Z]+", cell.attrib["r"])[0]
                fields[column] = shared[int(field.text)] if cell.attrib.get("t") == "s" else field.text
        records.append(fields)
    header = records.pop(0)
    if [header.get(k) for k in "EQU"] != ["Codice Comune formato alfanumerico", "Codice Comune numerico con 107 Province (dal 2017 al 2025)", "Codice Catastale del Comune"] or header.get("O") != "Sigla automobilistica":
        raise ValueError("Review changes to the official workbook column layout")
    identities = {}
    for row in records:
        istat, province, cadastral = row.get("E", ""), row.get("O", ""), row.get("U", "")
        if not re.fullmatch(r"\d{6}", istat) or not re.fullmatch(r"[A-Z]{2}", province) or istat in identities:
            raise ValueError(f"Unresolved or duplicate official municipality {istat}:{province}")
        identities[istat] = (province, cadastral)
    return identities



def rows(archive, member):
    return csv.DictReader(io.TextIOWrapper(archive.open(member), encoding="utf-8-sig", newline=""), delimiter=";")


archive_path = Path(sys.argv[1])
if hashlib.sha256(archive_path.read_bytes()).hexdigest() != DIGEST:
    raise SystemExit("Archive checksum differs; review and deliberately update the pinned snapshot.")
istat_path = Path(sys.argv[2])
if hashlib.sha256(istat_path.read_bytes()).hexdigest() != ISTAT_DIGEST:
    raise SystemExit("Official ISTAT workbook checksum differs; deliberately review and repin it.")
official = official_identities(istat_path)
provinces = {}
cadastral_codes = {}
codes = defaultdict(set)
with zipfile.ZipFile(archive_path) as archive:
    for row in rows(archive, "csv/gi_comuni.csv"):
        istat, province = row["codice_istat"], row["sigla_provincia"]
        if not re.fullmatch(r"\d{6}", istat) or not re.fullmatch(r"[A-Z]{2}", province) or istat in provinces:
            raise ValueError(f"Invalid or ambiguous municipality identity: {istat}:{province}")
        provinces[istat] = province
        cadastral_codes[istat] = row["codice_belfiore"]
    for row in rows(archive, "csv/gi_cap.csv"):
        istat, cap = row["codice_istat"], row["cap"]
        if istat not in provinces or not re.fullmatch(r"\d{5}", cap):
            raise ValueError(f"Unresolved municipality or malformed CAP: {istat}:{cap}")
        codes[f"{istat}:{provinces[istat]}"].add(cap)
if len(provinces) < 7800 or len(codes) / len(provinces) < .98:
    raise ValueError("Unexpectedly incomplete snapshot")
# Only crosswalk a province mismatch when the stable ISTAT AND unique Belfiore match.
# The runtime also verifies that the current territory row retains that exact Belfiore.
vendor_counts = Counter(cadastral_codes.values())
official_counts = Counter(cadastral for _, cadastral in official.values())
aliases = {}
for istat, (province, cadastral) in sorted(official.items()):
    vendor_province = provinces.get(istat)
    key = f"{istat}:{vendor_province}"
    if vendor_province == province or key not in codes:
        continue
    if (re.fullmatch(r"[A-Z][0-9]{3}", cadastral) and cadastral == cadastral_codes[istat]
            and vendor_counts[cadastral] == official_counts[cadastral] == 1):
        aliases[f"{istat}:{province}"] = {"vendor_key": key, "cadastral": cadastral}
covered = sum(f"{istat}:{province}" in codes or f"{istat}:{province}" in aliases
              for istat, (province, _) in official.items())
if covered / len(official) < .98:
    raise ValueError("Unexpectedly incomplete coverage against the pinned official ISTAT reference")
data = {"version": VERSION, "municipalities": {key: sorted(value) for key, value in sorted(codes.items())}, "aliases": aliases}
output = Path(__file__).resolve().parents[1] / "resources" / "data" / "italian-cap" / f"garda-{VERSION}.json"
with output.open("w", encoding="utf-8", newline="\n") as handle:
    json.dump(data, handle, ensure_ascii=True, separators=(",", ":"))
    handle.write("\n")
print(f"Published {len(codes)}/{len(provinces)} Garda municipalities, {sum(map(len, codes.values()))} distinct municipality-CAP pairs")
print(f"Matched {covered}/{len(official)} active ISTAT municipality identities including {len(aliases)} exact cadastral crosswalks")
