# Changelog

All notable changes, newest first. Numbers follow MAJOR.MINOR.PATCH
(see docs/ops/release.md). Write new notes under "Unreleased";
`php artisan release:make` moves them under the new number.

## Unreleased

## 0.10.0 - 2026-11-16

- Runs from a folder of a shared host (`public_html/erp` -> `example.com/erp`)
  as well as a domain's root, from the same zip: the zip's own `.htaccess`
  keeps code, `.env`, `storage` and `vendor` out of reach, the app learns its
  folder from the web server, and every API call, picture, service worker,
  manifest and careers link carries it (SUBDIR-1). A fresh copy in a folder
  opens its installer there too.
- The release zip leaves out developer tools' files (`.claude`, `.kilo`,
  `.vscode`, `.idea`, `CLAUDE.md`).

## 0.9.0 - 2026-11-16

- First numbered release: tenancy, rules, modules, partners and white-label,
  self-serve and portals, offline sync, security and monitoring, HRM,
  Attendance, Payroll, Accounting, Education, health sectors and the installer.
- Installable zip (`release:make`) and terminal upgrade (`app:upgrade`).
