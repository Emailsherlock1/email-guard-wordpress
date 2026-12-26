# Changelog

## Unreleased

- The typo suggestion at a blocked field now also works without an API call:
  when the bundled disposable list blocks a domain one typing slip away from a
  large mail provider (gmial.com, hotmial.com), the plugin finds the provider
  itself. This works without a key and sends no request.

## 0.6.0

- New setting "Client ID" for agencies: with a key of a provider account, every
  request (verify, decision events, connection test, "Your domain" tab) carries
  it as `X-Client-Id`, so usage and dashboard data land on that client. Without
  one no header is sent.
- The connection test tells a rejected client ID from a rejected key.
- Stored answers of the API are tied to the client ID as well as the key, so a
  change of either shows nothing of the old account.
- New tab "Your domain" under Settings > Email Guard. One button starts DMARC
  monitoring for the host of the site address (`POST
  /v1/domains/{domain}/dmarc`); the tab then shows the record to publish, the
  result of a live check (`/dmarc/check`), the next DMARC steps
  (`/next-steps`) and the latest changes (`/changes`). It asks nothing before
  that button is pressed, and reads steps and changes at most once an hour,
  only when the tab is opened. Rows about detected website technology are
  counted, not listed. Every refusal of the API has a message and, where the
  dashboard can help, a link.
- The tab needs a key with the `monitoring:read` and `monitoring:write`
  scopes: a Guard key created with "Allow domain monitoring" ticked, or an
  ordinary API key.
- What the API answered is stored with a hash of the key and the domain, so
  after a change of either nothing of the old account is shown. Uninstall
  removes it.
- New filter `hostsherlock_email_guard_domain` for a site whose mail runs on
  another domain.
- A blocked address shows the typo suggestion of the verify API in the message
  at the field ("Did you mean jane@gmail.com?"), after your own message too.
  The decision, the log and the decision events are unchanged. Addresses the
  local checks block (syntax, reserved domains, the bundled disposable list)
  never reach the API and get no suggestion. The filter
  `hostsherlock_email_guard_denied_message` receives the message with the
  suggestion, the suggested address HTML-escaped.

## 0.5.0

- Implements email-guard-spec 1.8.0: the signals `blocked_domain`,
  `free_email` and `parked`, read from the fields `domain.blocked`,
  `free_email` and `parked` of the verify response.
- A domain on the HostSherlock blocklist is blocked by default. This holds for
  sites that already have a key too: such an address passed before.
- A parked domain is flagged by default.
- Free mail is set per form (`free_email_actions`), one Block / Flag / Allow
  select for each detected form under Policy. Every form starts on Allow. An
  address refused only for being free mail gets the default message "Use your
  business email address for this form."; a message of your own still wins.
- One address on two forms in the same request is checked once per free mail
  action, not once in total, so each form gets its own decision.
- New action `hostsherlock_email_guard_decision`: fires once per checked
  address with the decision (`action`, `verdict`, `reasons`, `degraded`,
  `domain`) and the context (`adapter`, `form_id`), for allow, review and
  deny. The address is not passed. An exception from a listener does not
  change the form outcome.
- `GuardService::check()` takes the form plugin's own form id as an optional
  third argument.

## 0.4.0

- `readme.txt` has a Screenshots section; the images live in
  `.wordpress-org/` and go to the SVN `assets/` folder, not into the zip.
- A key the API refuses for lack of credits is visible: an HTTP 402 on the
  verify call (`verify_allowance_exhausted`, `insufficient_credits`) puts a
  notice on the dashboard and the settings screen, with the reason and a link
  to the billing page. It goes away after the next live check that works or a
  connection test that finds credits. A timeout or an outage shows nothing,
  and the form decision on a 402 is unchanged (`fail_open` decides).
- The settings screen shows credit balance and plan from `GET /v1/credits`,
  as of the last connection test. With decision events on, the test now reads
  that endpoint after its test event.
- Decision events are opt-in: the new setting `send_events` ("Send decision
  events to my HostSherlock dashboard") is off by default, also for sites that
  already have a key, and nothing goes to `POST /v1/guard/events` while it is
  off. The verify call stays on with the key.
- The connection test sends no test event while decision events are off; it
  used to send one either way.
- The user agent no longer carries the site URL.
- `readme.txt` lists every endpoint, every field sent and what a verify call
  stores; the plugin registers the same as suggested privacy policy text.
- `readme.txt` changelog starts at the first WordPress.org version. This file
  keeps the full history.
- WooCommerce: the Checkout block (the default checkout since WooCommerce
  8.3) is protected. It posts to the Store API, which never fired the classic
  `woocommerce_after_checkout_validation` hook, so a blocked address went
  through. The adapter now also hooks
  `woocommerce_store_api_checkout_update_order_from_request` and rejects with
  the configured message; same policy, decision log and telemetry.
- Release packaging: `.distignore` and `composer build`
  (`bin/build-zip.php`) produce the WordPress.org zip with only the plugin
  file, `uninstall.php`, `readme.txt`, `LICENSE`, `includes/`, `assets/` and
  `data/`; a test asserts that list.
- `Tested up to: 7.2`.
- Uninstall removes the options on every site of a network, not only the
  first 100.
- `vendor/bin/phpcs` is clean.
- `data/LICENSE` carries the MIT notice of disposable/disposable-email-domains,
  the source of the bundled list; `readme.txt` names it too.
- Bundled disposable snapshot refreshed: version 2026.12.23, 119,603 domains
  (was 2026.06.13, 73,537).
- `vendor/bin/phpcs` checks PHP 7.4 compatibility (PHPCompatibilityWP), and
  CI runs PHPUnit and phpcs on PHP 7.4 and 8.5.
- The connection test shows WordPress's own error text when the API cannot
  be reached, without the "Verify API request failed" prefix (the test
  calls the events endpoint).
- The same address checked twice in one request (WooCommerce checkout with
  account creation) costs one API call and one logged and reported
  decision.

## 0.3.0

Conformant to email-guard-spec 1.7.0 (was 1.4.0); the vendored vectors now
include `spam-trap.json` and `fo-013` to `fo-021` in `fail-open.json`.

- Spec 1.5.0: the `spam_trap` signal. A response with `spam_trap: true`
  fires it when the policy lists `spam_trap`; `spam_trap_type` rides along on
  the result, informational. The settings screen has a policy row for it,
  default flag. Two active signals give one action and one reason each,
  appended in the order of the spec's signal table (`relay`, `spam_trap`).
  The signal vocabulary lives in one class, `Guard\Signal`.
- Spec 1.7.0: the server-signalled degrade. A 2xx response with
  `degraded: true` (the API sends it when the account's monthly guard quota
  is used up) is a degraded check: verdict `unknown`, no signal, and
  `fail_open` alone decides, so a policy that blocks `unknown` no longer
  rejects every submission until the month turns. The reasons come from
  `decision.reasons` (today `quota_exhausted`); no other body field is read.
  `api_unavailable` now marks only a degrade caused by a transport failure.
- Spec 1.6.0 (`property_key` on telemetry events) needed no change: the
  reporter already sent the site key as `property_key` and omits it when
  none is set.
- `Guard::SPEC_VERSION` is `1.7.0`, so telemetry events report it.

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
