# Changelog

All notable changes to this project are documented in this file.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.1.0] - 2026-10-30

### Added

- Plugin bootstrap with constants, Action Scheduler 4.2 (Composer, not prefixed) and a notice when `vendor/` is missing.
- Reflection-based autowiring container with `get()`, `has()` and `replace()`.
- `manage_sortcapy` and `review_sortcapy` capabilities, granted to administrators on activation and removed on uninstall.
- `GET /sortcapy/v1/health` REST endpoint with a JSON schema.
- SortCapy admin page: React and TypeScript app with shadcn/ui, Tailwind CSS v4 scoped to `#sortcapy-root` and a reusable TanStack `DataTable`.
- wp-env development (:8888) and test (:8889) sites, demo content script.
- PHPCS, PHPStan, PHPUnit (unit and integration), Vitest, Playwright, Plugin Check and GitHub Actions CI.
