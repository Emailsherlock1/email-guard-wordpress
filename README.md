# email-guard-wordpress

WordPress integration for [Email-Guard](https://github.com/Emailsherlock1/email-guard-spec):
blocks junk email addresses at form submit, before they reach your database.

`deleted+user274@deleted.invalid` passes the browser's email check. So does
every disposable address. This plugin ports
[email-guard-core-php](https://github.com/Emailsherlock1/email-guard-core-php)
to the WordPress runtime (PHP 7.4+, WP HTTP API, no composer at runtime):
syntax profile, reserved TLDs, 119k+ disposable domains, all checked locally
with zero latency. A [HostSherlock API key](https://www.hostsherlock.com/api/docs)
adds live MX, SMTP probe, a fresh disposable list, the signals for relay
services, spam traps, blocklisted domains, free mail providers and parked
domains, and the guard dashboard.

Implements email-guard-spec **1.8.0** and passes the full conformance vector
set (vendored under `tests/vectors/`).

## Protected forms

| Surface | Hook | Active when |
|---|---|---|
| Comments | `pre_comment_approved` | always |
| Registration | `registration_errors` | always |
| WooCommerce checkout (block and classic) + registration | `woocommerce_store_api_checkout_update_order_from_request` (Checkout block), `woocommerce_after_checkout_validation` (classic checkout), `woocommerce_registration_errors` | WooCommerce installed |
| Contact Form 7 | `wpcf7_validate_email(*)` | CF7 installed |
| WPForms | `wpforms_process` | WPForms installed |
| Gravity Forms | `gform_field_validation` | Gravity Forms installed |
| Elementor Pro forms | `elementor_pro/forms/validation/email` | Elementor Pro installed |
| Fluent Forms (5.0+) | `fluentform/validate_input_item_input_email` | Fluent Forms installed |
| Ninja Forms | `ninja_forms_submit_data` (email fields read from the saved form) | Ninja Forms installed |
| Formidable Forms | `frm_validate_email_field_entry` | Formidable installed |

Each surface is one class implementing `AdapterInterface`
(`includes/Adapters/`). Another form plugin means one more adapter, wired in
via the `hostsherlock_email_guard_adapters` filter.

## Policy is yours

Per verdict class (`invalid`, `disposable`, `role`, `catch_all`, `unknown`)
and per signal (`relay`, `spam_trap`, `blocked_domain`, `parked`): **block**
(reject with a message at the field), **flag** (pass, but hold comments for
moderation and record the decision), or **allow**. Configured under Settings >
Email Guard, mapped onto the spec's `block_on` / `review_on`. Defaults follow
the spec (block invalid, disposable and blocked_domain) plus relay, spam_trap
and parked flagged.

The signal `free_email` (Gmail, web.de) is set per form, `allow` on every form
by default: a B2B lead form can refuse free mail while the comments stay open.
An address refused for that alone gets its own default message, since its
mailbox works. All five signals need an API key.

**Fail-open is the default on purpose.** If the API is unreachable, or
answers `degraded: true` because the account's monthly guard quota is used
up (spec 1.7.0), local checks keep working and the rest passes. Either way
`block_on` / `review_on` do not apply, so blocking `unknown` never turns an
outage or an empty quota into a blocked form. `fail_open` is a checkbox in the
policy section.

## React to a decision

`hostsherlock_email_guard_decision` fires once per checked address and
request, for allowed, flagged and denied addresses alike (twice when two forms
check the same address in one request and treat free mail differently):

```php
add_action( 'hostsherlock_email_guard_decision', function ( $decision, $context ) {
	if ( 'deny' !== $decision['action'] ) {
		return;
	}

	wp_remote_post( MY_SLACK_WEBHOOK_URL, array(
		'blocking' => false,
		'headers'  => array( 'Content-Type' => 'application/json' ),
		'body'     => wp_json_encode( array(
			'text' => sprintf( 'Blocked %s on %s: %s', $decision['domain'], $context['adapter'], implode( ', ', $decision['reasons'] ) ),
		) ),
	) );
}, 10, 2 );
```

| Argument | Key | Value |
|---|---|---|
| `$decision` | `action` | `allow`, `review` (flagged) or `deny` |
| | `verdict` | `valid`, `invalid`, `disposable`, `role`, `catch_all` or `unknown` |
| | `reasons` | list of reason codes, possibly empty |
| | `degraded` | `true` when the API could not check the address |
| | `domain` | lowercased domain, `null` when the input had no usable one |
| `$context` | `adapter` | which surface: `comments`, `registration`, `woocommerce`, `contact_form_7`, `wpforms`, `gravity_forms`, `elementor_forms`, `fluent_forms`, `ninja_forms`, `formidable_forms`, or the id of your own adapter |
| | `form_id` | the form plugin's own form id as a string; `null` for comments, registration and WooCommerce |

- **The address is not in the arguments, only its domain.** The part before
  the @ is personal data. If you need it, read it from the request yourself;
  where it ends up is then your responsibility.
- An address checked twice in one request (WooCommerce checkout with account
  creation) fires once, with the context of the first check.
- Listeners run while the visitor waits for the form. Send HTTP calls
  non-blocking or queue them.
- A listener cannot change the decision, and one that throws does not break
  the form: the exception is caught, listeners after it are skipped, and with
  `WP_DEBUG` on it goes to the error log.
- Your own adapter passes its form id as the optional third argument of
  `GuardService::check()`.

## Decision events (opt-in)

Off by default. With an API key set and "Send decision events to my
HostSherlock dashboard" turned on (`send_events`), each decision is reported
(batched, on `shutdown`, non-blocking, fail-silent) to
`POST /v1/guard/events`. Never the address. The optional site key from your
HostSherlock Guard property rides along as `property_key` so the dashboard
attributes decisions to this site. An API key alone turns on the verify call
only, and the connection test then sends no event.

`readme.txt` ("External services") lists every field, and
`includes/Admin/PrivacyPolicy.php` carries the same facts as suggested privacy
policy text. A new event field goes into both; `tests/DisclosureTest.php`
fails until it does.

## One key for many client sites (agencies)

A key of a HostSherlock provider account can work in one of its client
accounts. The setting "Client ID" (`client_id`) names the client this site
belongs to, by the number in the ID column of the customer list
(`/admin/my/clients`). Every request then carries it as `X-Client-Id`, so usage,
decision events and domain monitoring land on that client. Without one the
header is absent, never empty: the API refuses an empty one.

- `Guard\RequestHeaders` is the only place that builds the key and client
  headers. A new API call takes them from there; `tests/ClientIdTest.php` fails
  on a second place.
- Only a number is saved. Anything else keeps the saved ID and shows an error,
  so a typo does not book the site on the agency's own account.
- The connection test tells three answers apart: key rejected (401), key valid
  but client not reachable (404 `client_not_found`), key valid but not of a
  provider account (400 `client_id_not_allowed`).
- On a form, a refused client ID degrades the check like any failed API call:
  the local checks run and `fail_open` decides.

## Key status in wp-admin

A verify call answered with HTTP 402 degrades like any failed call, and
`KeyStatus` remembers its error code in a transient. `Admin\KeyNotice` shows
it on the dashboard and the settings screen until a live check works again or
a connection test finds credits. The connection test also stores balance and
plan from `GET /v1/credits` for the card on the settings screen; no page load
calls the API.

## "Your domain" tab

`Admin\DomainTab` renders it, `DomainMonitor` calls the API and stores the
answers, `Admin\ApiRefusal` maps each gate to a message and a link.

- Start and check are admin-post forms with a nonce each. `DomainMonitor`
  keeps the last setup answer in the option `hostsherlock_email_guard_domain`.
- Changes and next steps are read when the tab is opened after the start, and
  kept in a transient for an hour, a refusal for five minutes.
- Everything stored carries a hash of the API key with the client ID, and the
  domain. DMARC reports belong to one HostSherlock account, so an answer read
  with another key or for another client counts as absent.
- A 404 means the account does not watch the domain anymore: the stored setup
  is dropped and the start button comes back. The exception is
  `client_not_found`, which says nothing about the domain and drops nothing.
- `hostsherlock_email_guard_domain` filters the domain (default: host of
  `home_url()` without `www.`).

## Repo layout

```
hostsherlock-email-guard.php          plugin header + autoloader + boot
includes/Guard/          the ported decision engine (spec 1.8.0)
includes/Adapters/       one class per form surface
includes/Admin/          settings screen, domain tab, ajax connection test, key notice
data/                    bundled disposable snapshot (json) + its upstream licence
tests/                   PHPUnit suite incl. vendored conformance vectors
.wordpress-org/          icon, banner and screenshots for the SVN assets/ folder (not shipped)
bin/build-zip.php        builds the WordPress.org zip (not shipped)
```

## Development

```bash
composer install
composer test
vendor/bin/phpcs
composer build   # build/hostsherlock-email-guard.zip
```

`vendor/bin/phpcs` checks the WordPress standards and, through
PHPCompatibilityWP with `testVersion 7.4-`, any syntax or function newer
than PHP 7.4. The PHP 8 sniffs exist only in the PHPCompatibility 10 alphas,
so `composer.json` pins those. `composer.lock` is resolved for PHP 7.4
(`config.platform.php`), so it installs on 7.4 and on 8.x alike; run
`composer update` with that setting left in place.

GitHub Actions (`.github/workflows/ci.yml`) runs PHPUnit and phpcs on
PHP 7.4 and 8.5 for every pull request and every push to `main`.

`composer build` zips the checkout minus what `.distignore` lists, under a
`hostsherlock-email-guard/` folder. `tests/PackagingTest.php` holds the
paths the zip may contain; a new top-level file fails it until it is either
shipped on purpose or added to `.distignore`.

The suite runs without a WordPress checkout: the engine is plain PHP and the
adapters touch only the narrow WP surface stubbed in
`tests/Support/wp-stubs.php`. The conformance vectors are a vendored copy
from the spec repo; refresh them when the spec tags a new version.

## License

GPLv2 or later (WordPress plugin). The spec and core library remain MIT in
their own repos.
