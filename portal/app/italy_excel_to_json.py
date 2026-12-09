#!/usr/bin/env python3
"""
Study in Italy Excel  ->  JSON for the university catalogue (ur_universities / ur_programs).

    python portal/app/italy_excel_to_json.py "Study_In_Italy_Complete.xlsx" portal/app/migrations/data_032_italy_catalogue.json

Reads these sheets of the processing team's Italy workbook (the names may have trailing spaces):
  * Universities Status          one row per university: status, portal, fee, English certificate, intake dates, CGPA rule
  * MS Programmes ITALY- UPDATED master programmes, grouped under a numbered university block
  * BS Programs Open 2027        bachelor programmes
  * Direct Pre-enrollments MS    master programmes applied for through Universitaly (direct pre-enrolment)
  * Direct pre-enrollment BS     bachelor programmes, the same
  * No Courses SUBJECTS          subjects with no Italian programme (shown to officers by the Match Maker)
  * Italy Package 2027           the package / refund rules by CGPA (shown to officers by the Match Maker)

Nothing is invented: an empty cell stays empty. Dates that are real Excel dates become YYYY-MM-DD; text such as
"mid-to-late January" is kept exactly as written. Links lose the "?utm_source=chatgpt.com" tail.
Needs: pip install openpyxl
"""
import datetime as dt
import json
import re
import sys
import unicodedata

import openpyxl


# every spelling used in the workbook (after uni_key) -> one official name
CANON = {
    'padova': 'University of Padova', 'padua': 'University of Padova',
    'bologna': 'University of Bologna', 'bari aldo moro': 'University of Bari Aldo Moro', 'bergamo': 'University of Bergamo',
    'bozen bolzano': 'Free University of Bozen-Bolzano', 'brescia': 'University of Brescia',
    'ca foscari venice': "Ca' Foscari University of Venice", 'cagliari': 'University of Cagliari',
    'calabria': 'University of Calabria', 'calaberia': 'University of Calabria', 'calebria': 'University of Calabria',
    'camerino': 'University of Camerino', 'campania luigi vanvitelli': 'University of Campania Luigi Vanvitelli', 'cassino': 'University of Cassino',
    'catania': 'University of Catania', 'de catania': 'University of Catania', 'chieti pescara': 'University of Chieti-Pescara',
    'aquila': "University of L'Aquila", 'de aquila': "University of L'Aquila", 'l aquila': "University of L'Aquila",
    'eastern piedmont': 'University of Eastern Piedmont', 'ferrara': 'University of Ferrara',
    'florence': 'University of Florence', 'firenze': 'University of Florence', 'foggia': 'University of Foggia',
    'genova': 'University of Genova', 'genoa': 'University of Genova', 'insubria': 'University of Insubria', 'insurbia': 'University of Insubria',
    'macerata': 'University of Macerata', 'marceta': 'University of Macerata',
    'marche polytechnic': 'Marche Polytechnic University', 'marche politechnico': 'Marche Polytechnic University', 'messina': 'University of Messina',
    'milan': 'University of Milan', 'milan bicocca': 'University of Milano-Bicocca', 'milan bicoca': 'University of Milano-Bicocca', 'milano bicocca': 'University of Milano-Bicocca',
    'modena': 'University of Modena and Reggio Emilia', 'modena and reggio emilia': 'University of Modena and Reggio Emilia',
    'naples federico ii': 'University of Naples Federico II', 'napoli federico ii': 'University of Naples Federico II', 'nepales federico ii': 'University of Naples Federico II', 'univesity naples federico ii': 'University of Naples Federico II',
    'naples parthenope': 'University of Naples Parthenope', 'napoli parthenope': 'University of Naples Parthenope',
    'palermo': 'University of Palermo', 'parma': 'University of Parma', 'pavia': 'University of Pavia',
    'perugia': 'University of Perugia', 'peraguia': 'University of Perugia', 'pisa': 'University of Pisa', 'univesity pisa': 'University of Pisa',
    'politecnico milano': 'Politecnico di Milano', 'politecino milano': 'Politecnico di Milano', 'polotecnico milano': 'Politecnico di Milano', 'polytechnico milano': 'Politecnico di Milano',
    'politecnico torino': 'Politecnico di Torino', 'polytechnic turin': 'Politecnico di Torino', 'polytechnic universityof turin': 'Politecnico di Torino', 'polytechnico turin': 'Politecnico di Torino',
    'polytechnic bari': 'Polytechnic University of Bari', 'polytechnico bari': 'Polytechnic University of Bari', 'polytecnic bari': 'Polytechnic University of Bari',
    'sapienza': 'Sapienza University of Rome', 'sapienza rome': 'Sapienza University of Rome', 'roma la sapienza': 'Sapienza University of Rome',
    'rome tor vergata': 'University of Rome Tor Vergata', 'roma tor vergata': 'University of Rome Tor Vergata', 'tor vergata': 'University of Rome Tor Vergata', 'tor vergata rome': 'University of Rome Tor Vergata',
    'roma tre': 'Roma Tre University', 'rome foro italico': 'University of Rome Foro Italico', 'foro italico rome': 'University of Rome Foro Italico',
    'salento': 'University of Salento', 'salerno': 'University of Salerno', 'sassari': 'University of Sassari', 'siena': 'University of Siena',
    'teramo': 'University of Teramo', 'trento': 'University of Trento', 'trieste': 'University of Trieste', 'turin': 'University of Turin',
    'tuscia': 'University of Tuscia', 'udine': 'University of Udine', 'univesity udine': 'University of Udine', 'urbino': 'University of Urbino', 'verona': 'University of Verona',
}


def uni_key(name):
    s = unicodedata.normalize('NFKD', str(name or '')).encode('ascii', 'ignore').decode().lower()
    s = re.sub(r'\(.*?\)|\*', ' ', s)
    s = re.sub(r'[^a-z0-9]+', ' ', s)
    s = re.sub(r'\b(the|university|universita|universit|univeristy|degli|deli|studi|of|di|dii|della|del)\b', ' ', s)
    return ' '.join(s.split())


def canon(name):
    """Official name for any spelling, or None for junk cells ("ff", "Air")."""
    n = clean(name)
    if not n:
        return None
    k = uni_key(n)
    if k in CANON:
        return CANON[k]
    return n.replace('*', '').strip() if re.search(r'universit|politec|polytech', n, re.I) else None


def prog_key(name):
    s = unicodedata.normalize('NFKD', str(name or '')).encode('ascii', 'ignore').decode().lower()
    s = re.sub(r'\s+1 jan$', '', s.strip())
    return ' '.join(re.sub(r'[^a-z0-9]+', ' ', s).split())


SMALL = {'and', 'of', 'for', 'in', 'the', 'to', 'on', 'with', 'a', 'an', 'at', 'by', 'or'}


def nice(name):
    """ALL CAPS programme names from the English-programmes sheet -> Title Case (other names stay as written)."""
    n = clean(name)
    if not n or n != n.upper():
        return n
    words = n.lower().split(' ')
    return ' '.join(w if (i and w in SMALL) else w[:1].upper() + w[1:] for i, w in enumerate(words))


def clean(v):
    if v is None:
        return None
    if isinstance(v, (dt.datetime, dt.date)):
        return v.strftime('%Y-%m-%d')
    if isinstance(v, float) and v.is_integer():
        v = int(v)
    s = re.sub(r'\s+', ' ', str(v)).strip()
    return s or None


def url(v):
    s = clean(v)
    if not s or not re.match(r'https?://', s, re.I):
        return None
    s = re.sub(r'[?&]utm_source=chatgpt\.com$', '', s)
    return s


def cell_link(c):
    """URL in the cell, or behind the cell's hyperlink (cells often say just "Application Link")."""
    return url(c.value) or (url(c.hyperlink.target) if c.hyperlink is not None and c.hyperlink.target else None)


def sheet(wb, start):
    for ws in wb.worksheets:
        if ws.title.strip().lower().startswith(start.lower()):
            return ws
    return None


def fee(v):
    s = clean(v)
    if not s:
        return None, None, None
    if re.fullmatch(r'(no fee|0 ?fee|free)', s, re.I):
        return s, 0.0, 'EUR'
    m = re.search(r'(\d+(?:\.\d+)?)', s)
    amount = float(m[1]) if m and not re.search(r'varies|/', s, re.I) else None
    if re.fullmatch(r'\d+(\.\d+)?', s):
        s = s + ' EURO'
    return s, amount, ('EUR' if amount is not None else None)


def status(v):
    s = (clean(v) or '').upper()
    if s.startswith('OPEN'):
        return 'OPEN'
    if s.startswith('CLOS'):
        return 'CLOSE'
    return s or None


ENGLISH_HINT = re.compile(r'\b(IELTS|TOEFL|PTE|MOI|B1|B2|C1|CEFR|DUOLINGO|ENGLISH)\b', re.I)
CGPA_HINT = re.compile(r'(\d(?:\.\d{1,2})?\s*(?:/\s*4(?:\.0)?)?\s*\+?\s*CGPA|CGPA\s*\d|\d{2}\s*%|\d{2}\s*/\s*100|NO CGPA)', re.I)


def universities(wb):
    ws = sheet(wb, 'Universities Status')
    out = []
    if ws is None:
        return out
    head = None
    for row in ws.iter_rows():
        vals = [c.value for c in row]
        if head is None:
            if vals and clean(vals[1]) and 'universit' in (clean(vals[1]) or '').lower():
                head = True
            continue
        name = clean(vals[1]) if len(vals) > 1 else None
        if not name:
            continue
        g = lambda i: clean(vals[i]) if len(vals) > i else None
        apply_url = cell_link(row[4]) if len(row) > 4 else None
        video = cell_link(row[5]) if len(row) > 5 else None
        intakes = []
        for label, a, b in (('Intake 1', 8, 9), ('Intake 2', 10, 11)):
            if g(a) or g(b):
                intakes.append(f"{label}: {g(a) or '?'} → {g(b) or '?'}")
        for label, a in (('Intake 3', 12), ('Intake 4', 13)):
            if g(a):
                intakes.append(f'{label}: {g(a)}')
        f_text, f_amount, f_cur = fee(g(6))
        extra = [x for x in (g(15), g(16)) if x]
        out.append({
            'name': canon(name) or name.replace('*', '').strip(),
            'listed': bool(g(0)),                      # rows without a number are only names under the table
            'portal_name': g(2),
            'status': status(g(3)),
            'apply_method': None if apply_url else g(4),
            'apply_link': apply_url if apply_url and 'youtu' not in apply_url else None,
            'video_link': video if video and 'youtu' in video else (apply_url if apply_url and 'youtu' in apply_url else None),
            'apply_fee': f_text, 'fee_amount': f_amount, 'fee_currency': f_cur,
            'english_required': g(7),
            'opening': g(8), 'deadline': g(9),
            'intakes': '; '.join(intakes) or None,
            'cgpa_required': g(14),
            'notes': '; '.join(extra) or None,
        })
    return out


def ms_programmes(wb):
    ws = sheet(wb, 'MS Programmes ITALY')
    out = []
    uni = None
    site = None
    for row in ws.iter_rows(min_row=2):
        vals = [c.value for c in row] + [None] * 10
        a = clean(vals[0])
        name = clean(vals[1])
        if a and re.fullmatch(r'\d+', a) and not name:          # "12" : a new university block starts
            uni, site = None, None
            continue
        if a and not url(a):
            uni = a
        elif a and url(a):
            site = url(a)
        if not name or not uni:
            continue
        if name.lower() == uni.lower():                          # Politecnico di Milano lists itself once
            continue
        link = cell_link(row[7]) if len(row) > 7 else None
        f_text, f_amount, f_cur = fee(vals[3])
        req = clean(vals[2])
        note = clean(vals[8])
        out.append({
            'university': uni, 'university_site': site, 'name': name, 'degree_level': 'MASTER',
            'requirements_text': None if (req or '').upper() in ('N/A', 'NOT INDICATED', 'NOT SPECIFIC') else req,
            'apply_fee': f_text, 'fee_amount': f_amount, 'fee_currency': f_cur,
            'application_opening_date': clean(vals[4]), 'status': status(vals[5]), 'deadline': clean(vals[6]),
            'apply_link': link, 'link_label': None if link else clean(vals[7]),
            'english_required': note if note and ENGLISH_HINT.search(note) else None,
            'notes': note if note and not ENGLISH_HINT.search(note) else None,
            'source_sheet': 'Study_In_Italy_Complete.xlsx :: ' + ws.title.strip(),
        })
    return out


def bs_programmes(wb):
    ws = sheet(wb, 'BS Programs Open')
    out = []
    uni = None
    for row in ws.iter_rows(min_row=2):
        vals = [c.value for c in row] + [None] * 8
        if clean(vals[1]):
            uni = clean(vals[1])
        name = clean(vals[2])
        if not name or not uni:
            continue
        req = clean(vals[3])
        opening = clean(vals[5])
        out.append({
            'university': uni, 'name': name, 'degree_level': 'BACHELOR',
            'requirements_text': req,
            'english_required': req if req and ENGLISH_HINT.search(req) else None,
            'status': status(vals[4]),
            'application_opening_date': None if (opening or '').lower().startswith('not found') else opening,
            'deadline': clean(vals[6]),
            'source_sheet': 'Study_In_Italy_Complete.xlsx :: ' + ws.title.strip(),
        })
    return out


def direct(wb, start, level):
    ws = sheet(wb, start)
    out = []
    if ws is None:
        return out
    uni = None
    for row in ws.iter_rows(min_row=2):
        vals = [c.value for c in row] + [None] * 6
        if clean(vals[1]):
            uni = clean(vals[1])
        name = clean(vals[2])
        if not name or not uni or name.lower() == 'programme name':
            continue
        req = clean(vals[3])
        how = clean(vals[4])
        out.append({
            'university': uni, 'name': name, 'degree_level': level,
            'requirements_text': None if (req or '').upper() in ('N/A', '') else req,
            'portal_name': 'Universitaly (direct pre-enrolment)',
            'notes': how,
            'source_sheet': 'Study_In_Italy_Complete.xlsx :: ' + ws.title.strip(),
        })
    return out


def english_masters(wb):
    """Master's Degree Programs in English: programme, department, university, link."""
    ws = sheet(wb, 'Master')
    out = []
    if ws is None or 'english' not in ws.title.lower() and 'eng' not in ws.title.lower():
        return out
    for row in ws.iter_rows(min_row=2):
        vals = [c.value for c in row] + [None] * 4
        name, dept, uni = clean(vals[0]), clean(vals[1]), canon(vals[2])
        if not name or not uni or len(name) < 3:
            continue
        link = cell_link(row[3]) if len(row) > 3 else None
        out.append({
            'university': uni, 'name': nice(name), 'degree_level': 'MASTER', 'language': 'English',
            'apply_link': link, 'notes': ('Department: ' + dept) if dept else None,
            'source_sheet': 'Study_In_Italy_Complete.xlsx :: ' + ws.title.strip(),
        })
    return out


def merge(programs):
    """One row per university + programme + level. The first sheet wins; later sheets only fill empty values
    (the English-programmes sheet adds programme links to MS rows that have none)."""
    out, seen = [], {}
    for p in programs:
        p['university'] = canon(p['university']) or p['university']
        k = (uni_key(p['university']), prog_key(p['name']), p['degree_level'])
        if k in seen:
            first = seen[k]
            for f, v in p.items():
                if v not in (None, '') and first.get(f) in (None, ''):
                    first[f] = v
            continue
        seen[k] = p
        out.append(p)
    return out


def subject_notes(wb):
    notes = []
    ws = sheet(wb, 'No Courses SUBJECTS')
    if ws is not None:
        for r in ws.iter_rows(min_row=2, values_only=True):
            s, n = clean(r[0]), clean(r[1]) if len(r) > 1 else None
            if s:
                notes.append({'kind': 'no_course', 'subject': s, 'note': n or 'No course available'})
    ws = sheet(wb, 'Italy Package')
    if ws is not None:
        rows = [list(r) for r in ws.iter_rows(values_only=True)]
        # column A (course) with B = 50 % package CGPA, C = 30 % package CGPA ; column E = "No option available" subjects
        for r in rows[1:]:
            course = clean(r[0]) if r else None
            if course and len(r) > 2 and clean(r[1]) and clean(r[2]):
                notes.append({'kind': 'package', 'subject': course, 'note': f'50% package: CGPA {clean(r[1])} · 30% package: CGPA {clean(r[2])}'})
            for col, kind in ((4, 'package_30_only'), (5, 'package_no_refund'), (6, 'no_option')):
                v = clean(r[col]) if len(r) > col else None
                if v and not v.lower().startswith('if '):
                    notes.append({'kind': kind, 'subject': v, 'note': clean(rows[0][col])})
        for r in rows:
            for v in r:
                s = clean(v)
                if s and re.match(r'(if |gap is|admission is possible)', s, re.I):
                    notes.append({'kind': 'package_rule', 'subject': None, 'note': s})
    return notes


def main(src, dst):
    wb = openpyxl.load_workbook(src, data_only=True)
    data = {
        'source': src.replace('\\', '/').split('/')[-1],
        'country_code': 'IT',
        'converted_at': dt.datetime.now().strftime('%Y-%m-%d %H:%M'),
        'universities': universities(wb),
        'programs': merge(ms_programmes(wb) + bs_programmes(wb) + direct(wb, 'Direct Pre-enrollments MS', 'MASTER')
                          + direct(wb, 'Direct pre-enrollment BS', 'BACHELOR') + english_masters(wb)),
        'notes': subject_notes(wb),
    }
    with open(dst, 'w', encoding='utf-8') as f:
        json.dump(data, f, ensure_ascii=False, indent=1)
    with_link = sum(1 for p in data['programs'] if p.get('apply_link'))
    print(f"{with_link} programmes with their own link")
    print(f"{len(data['universities'])} universities, {len(data['programs'])} programmes, {len(data['notes'])} notes -> {dst}")


if __name__ == '__main__':
    if len(sys.argv) != 3:
        sys.exit(__doc__)
    main(sys.argv[1], sys.argv[2])
