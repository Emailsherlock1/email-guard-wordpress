=== HostSherlock Email Guard ===
Contributors: hostsherlock
Tags: email validation, disposable email, spam, comments, registration
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.6.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Blocks disposable and undeliverable emails in comments, signup, WooCommerce, Contact Form 7, WPForms, Elementor, Gravity Forms and more.

== Description ==

`deleted+user274@deleted.invalid` passes the browser's email check. So does every throwaway Mailinator address. Email Guard adds the missing layer: it checks the address the visitor typed before the submission goes through, and rejects or flags the junk at the field where it was typed.

**What runs on your server, with no account and no API key:**

* a strict syntax profile made for form input (quoted local parts and address literals are legal in mail headers, but nobody types them into your signup form)
* reserved domains that can never receive mail (`.test`, `.invalid`, `example.com`, and friends, per RFC 2606 and RFC 6761)
* a bundled snapshot of 119,000+ disposable-mail domains
* a typo suggestion in the message when that list blocks a mistyped provider such as `gmial.com` ("Did you mean jane@gmail.com?")

The bundled list is built from [disposable/disposable-email-domains](https://github.com/disposable/disposable-email-domains) (MIT License, full notice in `data/LICENSE`) plus domains HostSherlock detected itself.

**What a HostSherlock API key adds:**

* live MX and mailbox verification through the HostSherlock Verify API
* the current disposable list instead of the bundled snapshot
* detection of role addresses, catch-all domains, and relay or forwarding services (Apple Hide My Email, SimpleLogin)
* detection of domains on the HostSherlock blocklist, parked domains, and free mail providers (Gmail, web.de)
* a typo suggestion for mistyped addresses the API blocks, too
* a dashboard showing what the guard blocked on your site, if you turn on decision events
* the "Your domain" tab: DMARC setup for the domain your site runs on, with the DNS record to publish, the next steps, and the latest changes to the domain

**Protected forms**

* WordPress comments
* WordPress user registration
* WooCommerce checkout, both the Checkout block and the classic checkout, and account registration
* Contact Form 7 email fields
* WPForms email fields
* Gravity Forms email fields
* Elementor Pro form email fields
* Fluent Forms email fields
* Ninja Forms email fields
* Formidable Forms email fields

Each form has its own on/off toggle. The adapters for WooCommerce and the form plugins only activate when that plugin is installed.

**You decide the policy**

For each verdict class (invalid, disposable, role, catch-all, unverifiable) and for four signals, relay services, spam traps, blocklisted domains and parked domains, you choose: block the submission, flag it, or allow it. Flagged comments go to the moderation queue; other flagged submissions pass and show up in the decision log. Defaults: invalid addresses, disposable addresses and blocklisted domains are blocked, relay addresses, spam traps and parked domains are flagged, everything else passes.

Free mail addresses are set per form. Every form allows them until you change it, so your lead form can ask for a business address while your comments stay open to Gmail.

If the API is unreachable, or answers that your account's monthly Email Guard quota is used up, the guard degrades to its local checks and, by default, lets unverifiable submissions through. Your form never breaks because of our API.

**Privacy**

Without an API key the plugin sends nothing. With a key it sends the typed address to be verified. Decision events go out only if you turn them on, and the domain name of your site only if you start DMARC monitoring. The local decision log and the decision events carry the domain only (like `mailinator.com`), never the part before the @.

The plugin adds a suggested text for your privacy policy under Settings > Privacy > Policy Guide.

== External services ==

This plugin can use the HostSherlock API at `api.hostsherlock.com`. It is only called once you enter an API key. Without a key, no request leaves your server.

Every request carries your API key, your client ID if you entered one (header `X-Client-Id`), the name and version of this plugin in the user agent, and, like any web request, the IP address of your server. It does not carry your site URL. The "Your domain" tab (4. below) sends the domain name of your site, because that is what it asks about.

**1. Verification: `POST /v1/verify/single`, on as soon as a key is set**

* When: on form submit, for each address that passes the local checks.
* What is sent: the email address the visitor typed.
* Why: to check whether the mailbox can receive mail. HostSherlock looks up the DNS records of the domain and can ask its mail server whether the mailbox exists.
* What is stored with a Guard key: no address in plain text. The check writes nothing to your lookup history. Anything it adds to the HostSherlock result cache is a hash of the address with the technical result, the log of mailbox checks holds the domain and a hash of the part before the @, and the check counts against your monthly Guard quota.
* What is stored with an ordinary API key: the address in plain text, in your HostSherlock lookup history and in the result cache. Use a Guard key for this plugin.

**2. Decision events: `POST /v1/guard/events`, off by default**

* When: only after you turn on "Send decision events to my HostSherlock dashboard" under Settings > Email Guard. Sent after the response has gone to the visitor.
* Why: so your HostSherlock dashboard shows what the guard blocked.
* What is sent, one event per checked address:
  * `domain`: the domain of the address, never the address itself
  * `verdict`: the result, for example `disposable`
  * `action`: what the guard did, `allow`, `deny` or `review`
  * `reasons`: the reason codes behind the verdict
  * `degraded`: `true` when the API could not check the address (an outage, or a used-up quota)
  * `source`: `local` or `remote`, where the check ran
  * `integration`: always `wordpress-plugin`
  * `lib_version`: the plugin version
  * `spec_version`: the version of the Email Guard rules it follows
  * `property_key`: your site key, only if you entered one
* What is stored: these fields and the time, in your HostSherlock account.

**3. Connection test: only when you press "Test connection"**

* It reads your credit balance and plan from `GET /v1/credits` and shows them on the settings screen. Nothing but the key is sent.
* While decision events are on, it first sends one decision event without a domain, with the reason `connection_test`.

**4. "Your domain" tab: only after you press "Start DMARC monitoring"**

* What is sent: the domain name of your site address, as part of the request path. No data about your visitors.
* `POST /v1/domains/{domain}/dmarc`, when you press "Start DMARC monitoring": adds the domain to the domains your HostSherlock account watches and answers which DMARC record to publish.
* `POST /v1/domains/{domain}/dmarc/check`, when you press "Check the record now": looks the record up again.
* `GET /v1/domains/{domain}/changes` and `GET /v1/domains/{domain}/next-steps`: read the latest changes and the next DMARC steps when an administrator opens the tab, each at most once an hour. The next steps are read only once your report address is in the record. No other admin page reads them.
* What is stored at HostSherlock: the domain on the watch list of your account, and what its regular checks of the public DNS and website find. The watch goes on until you remove the domain in your HostSherlock dashboard; deleting the plugin does not end it. If you publish the record, receiving mail servers send their DMARC reports about the domain to HostSherlock.
* What is stored on your site: the last answers, tied to the API key they were read with, until you delete the plugin.

This service is provided by HostSherlock: [terms of service](https://www.hostsherlock.com/terms), [privacy policy](https://www.hostsherlock.com/privacy).

== Installation ==

1. Install and activate the plugin.
2. Done for local checks: comments and registration are protected right away.
3. Optional: create a Guard key on the Email Guard setup page of your [HostSherlock](https://www.hostsherlock.com) dashboard and enter it under Settings > Email Guard, then press "Test connection".
4. Optional: turn on "Send decision events to my HostSherlock dashboard" to see there what the guard blocked. With more than one site, create a Guard property for each and paste its site key, so decisions attribute to the right one.
5. Agencies: to run client sites with one key of your provider account, enter the ID of the client under "Client ID" on each site. See the FAQ.

== Frequently Asked Questions ==

= Does it work without a HostSherlock account? =

Yes. Syntax, reserved domains, and the bundled disposable list run locally and block the bulk of junk signups. An API key adds live verification and, if you turn on decision events, the dashboard.

= Will an API outage block my visitors? =

No. A failed API call degrades the check to the local rules, and by default the submission passes. You can flip this under Policy if you prefer to fail closed.

= What happens when my credits run out? =

The HostSherlock API then refuses the live check, and the guard falls back to its local rules like in an outage. Administrators see a notice with the reason on the dashboard and under Settings > Email Guard, until a live check works again.

= I run an agency. Can I use one key on all client sites? =

Yes, with a HostSherlock provider account, where each client is an account of its own below yours. Create one Guard key in the provider account and enter it on every site. Then enter the client's ID under Settings > Email Guard > Client ID. You find it in the ID column of the customer list in your HostSherlock dashboard.

Every request of that site then carries the ID in the header `X-Client-Id`, and checks, decision events and domain monitoring are booked on that client. Without a client ID they are booked on your own account.

"Test connection" tells you whether the key works and whether it reaches that client. Entering an ID with a key of an ordinary account makes the API refuse every request, and only the local checks run.

= What data leaves my site? =

Without a key: nothing. With a key: the typed address goes to the HostSherlock API to be verified. Domain-only decision events go there too, but only if you turn them on. The domain name of your site goes there only if you press "Start DMARC monitoring" on the "Your domain" tab. The External services section lists every field.

= The "Your domain" tab says my key cannot monitor domains =

A Guard key gets that right only if you tick "Allow domain monitoring" when you create it. It cannot be added to an existing key, so create a new one and enter it under Settings. The key can then read the reports and changes of every domain in your HostSherlock account, so leave the box off for a site other people manage.

= My mail runs on another domain than my site =

The "Your domain" tab uses the host of your site address without `www.`. The filter `hostsherlock_email_guard_domain` returns another one.

= Can I add my own form plugin? =

Yes. Implement the `AdapterInterface` and add your adapter through the `hostsherlock_email_guard_adapters` filter.

= Can I run my own code when an address is blocked or flagged? =

Yes. The action `hostsherlock_email_guard_decision` fires once per checked address, whether it was allowed, flagged or denied. It passes two arrays: the decision (`action`, `verdict`, `reasons`, `degraded`, `domain`) and the context (`adapter`, `form_id`). `action` is `allow`, `review` (flagged) or `deny`. `form_id` is `null` for comments, registration and WooCommerce.

`add_action( 'hostsherlock_email_guard_decision', 'my_guard_listener', 10, 2 );`

The address itself is not passed, only its domain. If your code needs the address, it has to read it from the request, and you are responsible for where it goes. Your code runs while the visitor waits for the form, so send slow requests non-blocking. If it throws an exception, the decision stands and the form carries on.

= Why did a legitimate address get blocked? =

Check the decision log under Settings > Email Guard. Each decision lists its reasons. If a domain is wrongly on the disposable list, report it to HostSherlock support.

== Screenshots ==

1. A disposable address rejected at the email field of a Contact Form 7 form.
2. The same address rejected in the WooCommerce Checkout block. No order is placed.
3. Settings: which forms are checked, and what happens for each verdict.
4. The decision log. It stores the domain, never the address.

== Changelog ==

= 0.6.1 =
* The typo suggestion at a blocked field, for example "Did you mean jane@gmail.com?", now also works without an API key, for mistyped addresses on the bundled list such as `gmial.com`.

= 0.6.0 =
* New: the "Your domain" tab starts DMARC monitoring for the domain of your site, shows the DNS record to publish and lists the latest changes. Needs an API key that may monitor domains.
* New: a blocked address with a typo shows the suggested spelling at the field, for example "Did you mean jane@gmail.com?". Needs an API key.
* New: agencies can run all client sites with one key. The "Client ID" setting books each site on its client.
* The connection test tells a rejected client ID from a rejected key.

= 0.5.0 =
* New: addresses at domains on the HostSherlock blocklist are blocked by default. Needs an API key.
* New: addresses at parked domains are flagged by default. Needs an API key.
* New: block, flag or allow free mail addresses per form. Off until you change it. Needs an API key.
* New: the action `hostsherlock_email_guard_decision` runs your own code on each decision.

= 0.4.0 =
* The version submitted for review to the WordPress.org plugin directory.
