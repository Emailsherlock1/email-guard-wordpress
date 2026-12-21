# Changelog

## 0.2.0

- The default API host is `https://api.hostsherlock.com`. Until 0.1.1 the
  plugin called `https://api.emailsherlock.com`, the API's previous host name,
  which keeps working until a date announced separately. The four places that
  carried the host (`Guard`, `Reporter`, `Settings`, `ConnectionTest`) read one
  constant, `Guard::DEFAULT_BASE_URL`. The `hostsherlock_email_guard_base_url`
  filter still overrides it.

## 0.1.1

- Fix: the syntax profile rejects a line feed at the end of the local part
  or of a domain label (`jane\n@example.com`, `jane@example\n.com`). The
  patterns anchored with a bare `$`, which PCRE also matches before a final
  `\n`; they now carry the `D` modifier. Conformant to email-guard-spec 1.4.0
  (vectors `syntax-025` to `syntax-028`).

## 0.1.0

First release.

- Decision engine ported from email-guard-core-php, conformant to
  email-guard-spec 1.3.0 (full vector set in the test suite).
- Local checks: syntax profile, reserved TLDs, bundled disposable snapshot.
- Remote check against `POST /v1/verify/single` with degrade-to-local
  (fail-open by default), relay signal support.
- Adapters: comments, registration, WooCommerce, Contact Form 7, WPForms,
  Gravity Forms, Elementor Pro forms, Fluent Forms, Ninja Forms, Formidable
  Forms; adapter pattern open via the
  `hostsherlock_email_guard_adapters` filter.
- Per-verdict block / flag / allow policy, per-form toggles, custom blocked
  message.
- Domain-only decision log (option-backed ring buffer) and domain-only
  telemetry to `POST /v1/guard/events` with optional `property_key`.
- Settings screen with ajax connection test (nonce + capability checked).
- Uninstall hook removes all options, multisite-aware.
