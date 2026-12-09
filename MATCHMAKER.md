# Match Maker (inside the Processing Portal)

Menu → **Match Maker** (every staff member; each person sees only the students they already see in the portal).
Also: student page → *University applications* → **🎯 Match Maker**, and Admin → OCR → *Matchmaker data* → **Open the Match Maker**.

## Flow

```
Study_In_Italy_Complete.xlsx ──(italy_excel_to_json.py)──► data_032_italy_catalogue.json ──(migration 032)──► ur_universities / ur_programs
                                                                                                              (Admissions Reader catalogue)
students (sheet values) ─┐                                                                                              │
                         ├─► student + where each value came from ──► Match Maker (app/matchmaker.php) ◄────────────────┘
student_match_profiles ──┘   (OCR'd documents, migration 031)               │
                                                                            ▼
                    same country → same level (MS/BS) → subject (direct / related) → CGPA rule → English → open window + link
                                                                            │
                    Ready · Direct · Related · CGPA to confirm · Closed watchlist  ──►  ➕ Shortlist  ──►  student_applications
                                                                                                         (Applications page)
```

* **Read only.** Matching never changes a student or a programme and never calls the internet or an AI. Only the
  **➕ Shortlist** button writes (one row in `student_applications`, status *Shortlisted*, logged in the activity log).
* **Conservative** (rules carried over from *ScholarshipHive Match Maker V1*, phases 1 – 4.5.7.4): a requirement the student
  clearly misses (CGPA below the minimum on the same scale, IELTS below the only IELTS option) removes the programme;
  anything unclear stays visible with what to check. Grades are never converted between the 4.0 scale and percentages.
* **Ready** needs: public university (type saved in the Reader), status OPEN, today inside the saved opening–deadline
  window, a safe apply link, and every check passed. Italian universities have no type saved yet, so set *Public* in the
  Admissions Reader to let programmes reach *Ready*.
* **Profile first:** a value read from the student's documents (OCR profile) wins over the sheet value. Missing level?
  The student page lets you “Try as Master / Bachelor” without saving.

## How to use (Menu → Match Maker)

1. **Run** — three boxes at the top: *One student* (type the name, pick from the list), *One country*, or *All students*.
   Each run checks every chosen student against every programme of their country and **saves** the result
   (tables `mm_runs`, `mm_results`, `mm_student_runs`, migration 034). A new run replaces that student's saved result.
2. **Students (left)** — everyone with a saved shortlist: how many universities fit, best fit %, missing data.
3. **Student (right)** — the shortlisted universities, best fit first. Each programme shows a fit %, a group
   (Ready / Direct match / Related subject / Check CGPA), green/amber chips (Level, Subject, CGPA, English, Admission) and,
   when opened, the side-by-side table **Student ↔ Programme** with the result of each comparison.
   **➕ Add to applications** puts it in the student's Applications (status Shortlisted).
4. **Search and add many at once** — above the programmes: a search box (programme or university, e.g. *mathematics*;
   the words are highlighted), a group filter and *Open now / Not in applications yet / CGPA meets*. Tick programmes
   (or *Select all shown*) and press **Add N selected to applications**. Programmes already in Applications have no tick box.
   The search on the left also finds students whose saved shortlist has that programme (*mathematics* → those students).

Fit %: subject 40 (direct) or 28 (related) + CGPA meets 25 + English meets 15 + open now 10 + apply link 10.
The 🏛 Universities tab lists the catalogue per country. Excel export per student: the ⬇ Excel button.

## Italy data (migration 033: old data out, new workbook in)

Migration 033 first makes an Admissions Reader backup workbook (on the volume, `reader_backups/`), then removes every
Italy university, programme, link, queued read and history row, and adds the workbook fresh: MS sheet, BS sheet,
direct pre-enrolment sheets and *Master's Degree Programs in English* (its links fill programmes that had none) plus the
*Universities Status* details. Italy stays in the country list and the Italy team's Reader access is kept.
Every programme starts as "not read yet", so the Reader can verify them all (Admissions Reader → Reader → Italy).
Programmes without their own link: use the Reader's "Find links".

## Updating the Italy data later

1. `pip install openpyxl`
2. `python portal/app/italy_excel_to_json.py "Study_In_Italy_Complete.xlsx" portal/app/migrations/data_033_italy_catalogue.json`
3. Copy `033_italy_catalogue_replace.php` to the next free number (e.g. `034_italy_catalogue_<date>.php`) so it runs once more,
   commit and push. It replaces Italy again (with a backup first) — Reader corrections made since are replaced by the sheet.

The 4 Dec 2026 workbook's MS sheet repeats 3 Bologna programmes in 86 rows (a copy mistake); the English-programmes
sheet supplies the rest of Bologna's programmes.
