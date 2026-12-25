<?php
/**
 * Suggested text for the site's privacy policy.
 *
 * @package HostSherlock\EmailGuardWp
 */

namespace HostSherlock\EmailGuardWp\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds a section to Settings > Privacy > Policy Guide. It says the same as
 * "External services" in readme.txt; a change to one belongs in the other.
 */
class PrivacyPolicy {

	/**
	 * Attach the hook. WordPress accepts policy content on admin_init only.
	 */
	public function register() {
		add_action( 'admin_init', array( $this, 'add_content' ) );
	}

	/**
	 * Hand the text to WordPress.
	 */
	public function add_content() {
		wp_add_privacy_policy_content( 'HostSherlock Email Guard', $this->content() );
	}

	/**
	 * Paragraphs with the class privacy-policy-tutorial are notes to the site
	 * owner; WordPress leaves them out when the text is copied.
	 *
	 * @return string HTML.
	 */
	private function content() {
		$owner_notes = array(
			__( 'Without an API key, Email Guard checks addresses on your own server and sends nothing to HostSherlock. Leave out the paragraphs about HostSherlock in that case. Leave out the paragraph about decision events unless you turned them on under Settings > Email Guard.', 'hostsherlock-email-guard' ),
			__( 'The text about what HostSherlock stores holds for a Guard key. An ordinary HostSherlock API key stores the checked address in plain text, in your HostSherlock lookup history and in the HostSherlock result cache.', 'hostsherlock-email-guard' ),
			__( 'The "Your domain" tab sends the domain name of this site to HostSherlock once you start DMARC monitoring there. It sends nothing about your visitors, so the text below does not mention it.', 'hostsherlock-email-guard' ),
		);

		$policy = array(
			__( 'When you enter an email address in a form on this site (for example a comment, a registration or a checkout), we check whether it can receive mail. This keeps throwaway and mistyped addresses out.', 'hostsherlock-email-guard' ),
			__( 'If the address passes the checks on our own server, we send it to the HostSherlock API (api.hostsherlock.com). HostSherlock looks up the DNS records of its domain and can ask its mail server whether the mailbox exists. The check stores no address in plain text: anything it adds to the HostSherlock result cache is a hash of the address with the technical result, and the log of mailbox checks holds the domain and a hash of the part before the @.', 'hostsherlock-email-guard' ),
			__( 'We also report the outcome of each check to our HostSherlock dashboard: the domain of the address (domain), the result (verdict), what the form did with it (action) and why (reasons), whether the check was degraded (degraded), whether it ran on our server or at HostSherlock (source), the name and version of the software (integration, lib_version, spec_version) and the key of this site (property_key). The full address is not part of it.', 'hostsherlock-email-guard' ),
			__( 'Each request to HostSherlock comes from our server, so it carries our server\'s IP address and not yours.', 'hostsherlock-email-guard' ),
			__( 'This site can keep a short log of the last checks. It holds the time, the form, the domain of the address and the result, never the address itself.', 'hostsherlock-email-guard' ),
		);

		$html = '';
		foreach ( $owner_notes as $note ) {
			$html .= '<p class="privacy-policy-tutorial">' . esc_html( $note ) . '</p>';
		}
		foreach ( $policy as $paragraph ) {
			$html .= '<p>' . esc_html( $paragraph ) . '</p>';
		}
		$html .= '<p>' . esc_html__( 'HostSherlock privacy policy:', 'hostsherlock-email-guard' ) . ' <a href="https://www.hostsherlock.com/privacy">https://www.hostsherlock.com/privacy</a></p>';

		return $html;
	}
}
