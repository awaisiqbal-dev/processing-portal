# Processing Portal — ScholarshipHive Edutancy

A production student-application processing portal for a study-abroad consultancy, built in **PHP 8 with a SQLite/PostgreSQL-ready data layer** and deployed on Railway. It manages the full application pipeline — from student intake and document collection to officer processing, stage tracking and admission outcomes — across multiple destination countries (Italy, France, Germany, Czechia/Austria, China and more).

> **Note:** This public copy contains the complete portal code only. All real operational data — the live database, student records, staff accounts and login credentials — has been removed.

## Overview

The portal replaces spreadsheet-based application tracking with one role-based system shared by three audiences:

- **Admins** — manage students, staff, officers, countries, university programs, consent templates, reports and backups.
- **Processing officers** — work their assigned students through each application stage, with remarks, document verification and progress tracking.
- **Students** — sign in to follow their application status and upload required documents.

## Key Features

- **Pipeline & stages** — every application moves through tracked stages with a full stage history, pending-since timers and reminder thresholds.
- **Document management** — student document uploads with verification workflow, generated consent documents (FPDF) per country/program, and custom document types.
- **OCR assistance** — admin OCR tools to extract data from student documents and export the results.
- **Admissions reader** — a built-in catalog of universities and programs (1,000+ programs) imported from admissions sheets, searchable from the portal.
- **Roles & permissions** — super admin, officers, counselors/leads and view-only accounts, with per-country team scoping, account approval and forced first-login password change.
- **Activity & audit** — activity logs, login history and staff-change tracking across the portal.
- **Operations** — scheduled cron reminders, database backup tools, CSV/spreadsheet exports, and CLI utilities for credential generation and super-admin recovery.

## Tech Stack

| Layer | Technology |
|---|---|
| Language | PHP 8 (no framework — custom MVC-style structure) |
| Database | SQLite (local/Railway), Turso/libSQL optional, PostgreSQL-ready migrations |
| PDF generation | FPDF |
| Deployment | Railway (Docker), Vercel configuration included |
| Front end | Server-rendered PHP templates, vanilla JS/CSS |

## Project Structure

```
api/                 Public API entry point
portal/
  admin/             Admin panel (students, staff, reports, OCR, backups)
  officer/           Officer workspace
  student/           Student portal
  api/               Internal JSON endpoints
  app/               Core: config, auth, migrations, pages, CLI tools
  assets/            CSS/JS assets
  cron/              Scheduled jobs
  uploads/           Student document uploads (empty in this copy)
Dockerfile, railway.json, vercel.json — deployment configuration
```

## Running Locally

See `HOW_TO_RUN.md` and `README-INSTALL.txt`. In short: serve the project with PHP's built-in server (or Docker via the included `Dockerfile`), copy `.env.example` to `.env`, and set your own secrets — this copy ships with no database and no credentials by design.

## Author

Built by **Awais Iqbal** — [github.com/awaisiqbal-dev](https://github.com/awaisiqbal-dev)
