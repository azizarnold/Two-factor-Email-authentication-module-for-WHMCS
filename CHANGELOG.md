# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).

---

## [3.1.0] - 2026-07-01

### Fixed
- `otp_activate()` now calls `_otp_ensureSchema()` as a safety net — WHMCS does not
  reliably invoke `otp_install()` for security modules on activation, causing the DB
  table and email template to be missing on first use.

### Changed
- Schema creation logic extracted into shared `_otp_ensureSchema()` helper (idempotent).

---

## [3.0.0] - 2026-07-01

### Added
- Email now sent via `localAPI('SendEmail')` — honours WHMCS SMTP configuration,
  logs to WHMCS email history, and uses an editable WHMCS email template.
- Email template **"OTP Verification Code"** auto-created on install with
  `{$otp_code}`, `{$expiry_minutes}`, and `{$client_name}` merge fields.
- `session_regenerate_id(true)` called on successful OTP verification (prevents
  session fixation attacks).
- All key settings now configurable in the WHMCS admin 2FA panel:
  code expiry, resend cooldown, max attempts, lockout duration.
- `logActivity()` calls added for full audit trail in WHMCS activity log.
- Database table now records `last_sent_at`, `last_ip`, and `last_user_agent`.
- `\WHMCS\Config\Setting` used for system config values instead of raw SQL queries.
- `mail()` retained only as a fallback when `localAPI` is unavailable (e.g. unit tests).

---

## [2.0.0] - 2026-07-01

### Security (fixes vs. original community module)
- Replaced `rand()` with `random_int()` (PHP CSPRNG).
- OTP now stored as bcrypt hash via `password_hash()` — never as plaintext.
- Added OTP expiry (codes expire after a configurable window).
- Added single-use enforcement — code is nulled immediately after successful verify.
- Added brute-force lockout after configurable number of failed attempts.
- Added server-side resend cooldown (was previously JS-only).
- Email delivery actually implemented (original had `return true` stub).
- SMS option removed (original was a non-functional stub).

### Added
- `otp_install()` — creates database table on install.
- `otp_uninstall()` — safe no-op with manual cleanup instructions.
- `otp_deactivate()` — removes user's OTP record when they disable 2FA.

### Fixed
- `whmcs.json` corrected — original was misidentified as the WHMCS YubiKey module,
  including Yubico branding and docs URLs.

---

## [1.0.0] - 2023-09-19 (original)

Original community module by unknown author. Published to GitHub with incomplete
email/SMS stubs, plaintext OTP storage, and incorrect module metadata.
