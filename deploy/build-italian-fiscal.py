"""Build the offline, source-verified Belfiore municipality snapshot."""
import csv
import hashlib
import io
import json
import re
import sys
import unicodedata
import zipfile
from datetime import date, datetime, timedelta
from pathlib import Path
from collections import defaultdict
from xml.etree import ElementTree as ET

GARDA_SHA = "527713cfb3870c13d0f36b72de66a355416e3cadb519aa2536859af0e7fb7216"
ISTAT_SHA = "83842076860450f7e482daecea6b7a769f5f93d0bf5b0d48802b44896d7a26d5"
VERSION = "2026-12-18"


def checked(path, expected):
    path = Path(path)
    if hashlib.sha256(path.read_bytes()).hexdigest() != expected:
        raise ValueError(f"Review and repin changed source: {path.name}")
    return zipfile.ZipFile(path)


def csv_rows(z, name):
    return list(csv.DictReader(io.TextIOWrapper(z.open('csv/' + name + '.csv'), encoding='utf-8-sig'), delimiter=';'))


def date_value(value):
    try:
        return datetime.strptime(value, '%d/%m/%Y').date()
    except ValueError:
        return None


def name_key(value):
    return re.sub(r'[^a-z0-9]', '', unicodedata.normalize('NFKD', value).encode('ascii', 'ignore').decode().lower())


def current_start(city, history):
    """Use vendor history solely to restrict current-record fallback, not infer historical names."""
    active = [r for r in history if r['stato_validita'] == 'Attivo' and r['codice_istat'] == city['codice_istat']]
    if len(active) != 1:
        return date.fromisoformat(VERSION)
    start = date_value(active[0]['data_inizio_validita'])
    if start is None:
        return date.fromisoformat(VERSION)
    key = name_key(city['denominazione_ita'])
    # Province/ISTAT recoding of the same named place does not break continuity.
    while True:
        previous = [date_value(r['data_inizio_validita']) for r in history
                    if name_key(r['denominazione_ita']) == key
                    and date_value(r['data_fine_validita']) == start - timedelta(days=1)]
        earlier = [d for d in previous if d is not None and d < start]
        if not earlier:
            return start
        start = min(earlier)


def official_rows(z):
    ns = {'x': 'http://schemas.openxmlformats.org/spreadsheetml/2006/main'}
    strings = [''.join(x.text or '' for x in row.findall('.//x:t', ns))
               for row in ET.fromstring(z.read('xl/sharedStrings.xml'))]
    root = ET.fromstring(z.read('xl/worksheets/sheet1.xml'))
    records = []
    for row in root.findall('x:sheetData/x:row', ns):
        values = {}
        for cell in row.findall('x:c', ns):
            value = cell.find('x:v', ns)
            if value is not None:
                col = re.match(r'[A-Z]+', cell.attrib['r'])[0]
                values[col] = strings[int(value.text)] if cell.get('t') == 's' else value.text
        records.append(values)
    header = records.pop(0)
    if [header.get(c) for c in 'EKOU'] != ['Codice Comune formato alfanumerico', 'Denominazione Regione', 'Sigla automobilistica', 'Codice Catastale del Comune']:
        raise ValueError('Review official workbook layout')
    return records


def main():
    with checked(sys.argv[1], GARDA_SHA) as garda, checked(sys.argv[2], ISTAT_SHA) as istat:
        cities = {r['codice_istat']: r for r in csv_rows(garda, 'gi_comuni')}
        histories = defaultdict(list)
        for r in csv_rows(garda, 'gi_comuni_validita'):
            histories[r['codice_belfiore']].append(r)
        result = {}
        for row in official_rows(istat):
            code, fiscal = row['E'], row['U']
            source = cities[code]
            if not re.fullmatch(r'\d{6}', code) or not re.fullmatch(r'[A-Z]\d{3}', fiscal) or fiscal != source['codice_belfiore'] or fiscal in result:
                raise ValueError(f'Ambiguous or unmatched cadastral identity: {code}, {fiscal}')
            result[fiscal] = [code, source['denominazione_ita_altra'], row['O'], row['K'], current_start(source, histories[fiscal]).isoformat()]
        if len(result) != 7894 or len(cities) != len(result):
            raise ValueError('Unexpected coverage')
        Path(sys.argv[3]).write_text(json.dumps(result, ensure_ascii=False, sort_keys=True, separators=(',', ':')) + '\n', encoding='utf-8')
        print(f'Verified {len(result)} unique active municipality identities.')


if __name__ == '__main__':
    main()
