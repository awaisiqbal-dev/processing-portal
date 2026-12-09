# Processing Portal

**The complete operating system for a study-abroad consultancy — student intake, documents, university matching, applications and outcomes in one role-based portal.**

![PHP](https://img.shields.io/badge/PHP-8-777BB4?logo=php&logoColor=white)
![Database](https://img.shields.io/badge/Database-SQLite%20%2F%20PostgreSQL--ready-003B57?logo=sqlite&logoColor=white)
![Deployment](https://img.shields.io/badge/Deploy-Docker%20%2F%20Railway-0B0D0E?logo=railway&logoColor=white)
![Status](https://img.shields.io/badge/Status-Live%20in%20production-success)

Processing Portal replaces the spreadsheets, paper files and chat threads that consultancies usually run on. Every student, document, deadline and university application lives in one system, visible to the right people at the right stage — and students can follow their own file live instead of asking for updates.

> **In production use**, the live system manages **400+ student profiles**, **2,800+ applications** and **4,700+ document records**, matched against a built-in catalogue of **1,000+ university programmes**.

> **About this public copy:** it contains the complete portal **code only**. All operational data — the live database, student records, staff accounts and credentials — has been removed. Every screenshot below was taken from a local demo instance seeded with fictional demo data.

---

## 🎯 Match Maker — the right programme for every student

Shortlisting universities by hand means reading hundreds of programme pages and comparing each one against a student's grades, degree and English scores. **Match Maker does that comparison for the whole catalogue in seconds.**

For one student, one country, or the whole caseload, it checks **every programme in the student's target country** through a fixed rule chain:

```
same country → same level (BS / MS) → subject (direct / related) → CGPA rule → English rule → open application window + apply link
```

- **Fit %** for every surviving programme — subject fit 40 (direct) or 28 (related) + CGPA met 25 + English met 15 + open now 10 + apply link 10.
- **Plain-language groups** — *Ready*, *Direct match*, *Related subject*, *Check CGPA*, *Closed watchlist* — each programme shows green/amber chips for Level, Subject, CGPA, English and Admission, plus a side-by-side **Student ↔ Programme** table explaining exactly what matched and what still needs checking.
- **Conservative by design.** A requirement the student clearly misses (CGPA below the stated minimum on the same scale, IELTS below the only stated option) removes the programme; anything unclear stays visible, flagged with what to verify. Grades are never converted between the 4.0 scale and percentages.
- **Read-only matching.** A run never changes a student or a programme and never calls the internet or an AI. The only write is the counsellor's own choice: **➕ Shortlist**, which creates the application (status *Shortlisted*) and logs it.
- **Profile first.** Values read from the student's own documents (OCR profile) win over sheet values, and every value shows where it came from.

Full design notes: [`MATCHMAKER.md`](MATCHMAKER.md).

![Match Maker](docs/screenshots/09-matchmaker.png)
![Match Maker results — 45 programmes checked for one student, best fit first](docs/screenshots/10-matchmaker-results.png)

---

## Overview

Three portals share one codebase and one database, each scoped to what its audience may see:

| Portal | Who | What they do |
|---|---|---|
| **Admin / Super Admin** | Consultancy management | Students, staff & roles, countries, programmes, consent templates, reports, backups, OCR, system health |
| **Processing officers** | Front-end & back-end teams | Work only their assigned students: stages, remarks, documents, applications, meetings, follow-ups |
| **Students** | Applicants | Follow their own journey, document checklist, applications and payments — nothing internal, ever |

Every student moves through an 8-step journey — **Registration → Document Collection → Application Processing → University Application → Offer Letter → Fee / Payment → Visa Processing → Final Completion** — computed automatically from the file's real state, with a complete history of who changed what, and when.

## Features

- **Pipeline & pending tracking** — stage engine with per-student journey, pending-since timers and 48-hour reminder thresholds; a Pending Tracker shows exactly which file is waiting on whom, per officer and per country.
- **Student workspace** — one page per student: journey, payments & instalments, meeting recordings, assignments, country sheet, documents, applications, consent, communication log, append-only remarks and a full audit history.
- **Documents & verification** — standard checklist per student (passport, CNIC, certificates, degree, IELTS, CV, bank statement, tax records) plus custom documents; a verification queue where officers mark documents Received → Verified or send them back with a reason.
- **OCR reading** — uploaded documents are read in the background; extracted fields build the student's Match Maker profile, with a per-student review screen to check values against the original.
- **Admissions Reader** — a living catalogue of universities and programmes (status, opening dates, deadlines, fees, CGPA and English requirements) that keeps itself up to date and records every change in a reviewable history.
- **University applications** — shortlist → submit workflow with deadlines, fees, portal links and per-application remarks, fed directly by the Match Maker.
- **Consent documents** — per-country consent templates and generated, signed consent PDFs (FPDF).
- **Reports** — operations & analytics report, officer pending reports, a daily work report, CSV/Excel exports and a per-student PDF dossier.
- **Roles & security** — super admin, admin, PMS lead, processing staff (front/back end), counsellors and view-only accounts; per-country team scoping; bcrypt passwords, forced first-login change, sign-in lockout, single-session enforcement, idle auto-logout, CSRF protection and a full activity log.
- **Operations** — a transactional migration runner that backs up the database before every migration and refuses to proceed if a core table loses rows; scheduled cron reminders; backup tools; CLI utilities for credential generation and super-admin recovery.

## Screenshots

*All screenshots are from a local demo instance with fictional demo data — the same code that runs in production.*

### Overview

| Sign in | Operations dashboard |
|---|---|
| ![Sign in](docs/screenshots/01-login.png) | ![Dashboard](docs/screenshots/02-dashboard.png) |

### Students

| Student registry | Student workspace |
|---|---|
| ![Students](docs/screenshots/03-students.png) | ![Student workspace](docs/screenshots/04-student-workspace.png) |

| Student portal (as the student sees it) |
|---|
| ![Student portal preview](docs/screenshots/05-student-portal-preview.png) |

### Applications & follow-up

| Applications — shortlisted → submitted | Pending tracker |
|---|---|
| ![Applications](docs/screenshots/06-applications.png) | ![Pending tracker](docs/screenshots/07-pending.png) |

| Officer pending reports |
|---|
| ![Pending reports](docs/screenshots/08-pending-report.png) |

### Match Maker

| Run a match | Results with fit % and rule chips |
|---|---|
| ![Match Maker](docs/screenshots/09-matchmaker.png) | ![Match Maker results](docs/screenshots/10-matchmaker-results.png) |

### Catalogue & documents

| Admissions Reader — 1,198 programmes | University programmes |
|---|---|
| ![Admissions Reader](docs/screenshots/11-reader.png) | ![Programmes](docs/screenshots/19-programs.png) |

| Verify documents | OCR |
|---|---|
| ![Verify documents](docs/screenshots/12-verify-docs.png) | ![OCR](docs/screenshots/13-ocr.png) |

| OCR — one student |
|---|
| ![OCR student](docs/screenshots/14-ocr-student.png) |

### Reports & team

| Operations & analytics report | Daily work report |
|---|---|
| ![Reports](docs/screenshots/15-reports.png) | ![Work report](docs/screenshots/16-work-report.png) |

| Team & roles | Processing officers |
|---|---|
| ![Staff](docs/screenshots/17-staff.png) | ![Officers](docs/screenshots/18-officers.png) |

| Student logins | Countries |
|---|---|
| ![Student logins](docs/screenshots/21-logins.png) | ![Countries](docs/screenshots/20-countries.png) |

| Consent templates |
|---|
| ![Consent templates](docs/screenshots/22-consent-templates.png) |

### Officer & student portals

| Officer dashboard | Officer — my students |
|---|---|
| ![Officer dashboard](docs/screenshots/23-officer-dashboard.png) | ![Officer students](docs/screenshots/25-officer-students.png) |

| Officer — Match Maker results | Student portal |
|---|---|
| ![Officer Match Maker](docs/screenshots/24-officer-matchmaker.png) | ![Student portal](docs/screenshots/26-student-portal.png) |

## Tech stack

| Layer | Technology |
|---|---|
| Language | PHP 8 (no framework — custom MVC-style structure) |
| Database | SQLite in production; Turso/libSQL optional; PostgreSQL-ready data layer |
| Front end | Server-rendered PHP templates, vanilla JavaScript & CSS |
| PDF generation | FPDF (consent documents, student dossiers) |
| Spreadsheets | Built-in XLSX writer/reader for exports and catalogue imports |
| Deployment | Docker on Railway (persistent volume); Vercel configuration included |
| Jobs | PHP CLI cron (OCR reading, reminders) |

## Architecture notes

- **One shared core, three thin portals.** `portal/admin/`, `portal/officer/` and `portal/student/` are thin entry points; every page body lives once in `portal/app/pages/` and is role-checked on each request — an officer only ever queries students assigned to them, and a student only ever their own file, taken from the session rather than the URL.
- **Migrations are part of the product.** 30+ numbered migrations evolve the schema in place; the runner takes a verified backup first, runs each migration in a transaction, and aborts if a core table's row count would drop.
- **The catalogue is data, the rules are code.** Universities and programmes live in `ur_universities` / `ur_programs`; the Match Maker and the student journey are pure rule engines over that data — deterministic, testable, and identical on every run.
- **No build step.** Server-rendered pages, one stylesheet, one script file — the whole portal deploys as plain PHP files plus a database file.

## Project structure

```
api/                 Public API entry point
portal/
  admin/             Admin & super-admin entry points
  officer/           Processing officer entry points
  student/           Student portal entry points
  api/               Internal JSON endpoints
  app/               Core: config, auth, migrations, pages, Match Maker, OCR, CLI tools
  assets/            CSS / JS assets
  cron/              Scheduled jobs
  uploads/           Student document uploads (empty in this copy)
docs/screenshots/    Screenshots of the running portal (demo data)
Dockerfile, railway.json, vercel.json — deployment configuration
```

## Running locally (demo)

Requirements: PHP 8.1+ with `pdo_sqlite`. From the project folder:

```bash
# 1. Create the database schema (a fresh, empty SQLite file)
PORTAL_SQLITE=/tmp/portal-demo.sqlite php portal/app/migrate.php

# 2. Serve the portal (PORTAL_COOKIE_SECRET signs the session cookies — set any long random value)
PORTAL_SQLITE=/tmp/portal-demo.sqlite \
PORTAL_COOKIE_SECRET=change-me-long-random-string \
php -S localhost:8000 -t portal portal/router.php
```

Open http://localhost:8000 and sign in. Create the first super-admin with the included recovery utility (`portal/app/cli_reset_super_admin.php`) once a user exists, or add users from **Team** after the first sign-in. See `HOW_TO_RUN.md` and `README-INSTALL.txt` for the full deployment guides (cPanel, Railway, Docker).

## Author

Built by **Awais Iqbal** — [github.com/awaisiqbal-dev](https://github.com/awaisiqbal-dev)
