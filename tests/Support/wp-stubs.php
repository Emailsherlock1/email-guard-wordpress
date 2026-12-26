<?php
/**
 * Minimal WordPress test doubles: an in-memory options store, a working
 * hook registry (so adapter tests can fire the same filters WordPress
 * would), WP_Error, and the escaping/i18n helpers the plugin calls.
 *
 * Shared by every test. Plugin-specific fakes (a WPForms process stub, a
 * CF7 validation result) belong in the test file that needs them, not here.
 */

define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MONTH_IN_SECONDS', 30 * 86400 );
define( 'WP_DEBUG', true );

$GLOBALS['wp_stub_options']    = array();
$GLOBALS['wp_stub_transients'] = array();
$GLOBALS['wp_stub_filters']    = array();

/** Seconds each transient was stored for. */
$GLOBALS['wp_stub_transient_ttl'] = array();

/** Id of the current admin screen. */
$GLOBALS['wp_stub_screen'] = 'dashboard';

/** Messages of add_settings_error(). */
$GLOBALS['wp_stub_settings_errors'] = array();

/** Site address. */
$GLOBALS['wp_stub_home'] = 'https://example.test';

/** Every request made through the WordPress HTTP API: method, url, args. */
$GLOBALS['wp_stub_http_requests'] = array();
/** What the next requests answer: a WP_Error, array( 'code' => int, 'body' => string ), or a Closure from the URL to one of them. */
$GLOBALS['wp_stub_http_response'] = array( 'code' => 200, 'body' => '{}' );

/**
 * Reset all stub state between tests.
 */
function wp_stubs_reset() {
	$GLOBALS['wp_stub_options'] = array();
	$GLOBALS['wp_stub_filters'] = array();

	$GLOBALS['wp_stub_transients'] = array();
	$GLOBALS['wp_stub_screen']     = 'dashboard';
	$GLOBALS['wp_stub_home']       = 'https://example.test';

	$GLOBALS['wp_stub_transient_ttl'] = array();

	$GLOBALS['wp_stub_settings_errors'] = array();

	$GLOBALS['wp_stub_http_requests'] = array();
	$GLOBALS['wp_stub_http_response'] = array( 'code' => 200, 'body' => '{}' );
}

function wp_remote_post( $url, $args = array() ) {
	$GLOBALS['wp_stub_http_requests'][] = array( 'method' => 'POST', 'url' => $url, 'args' => $args );

	return wp_stub_http_answer( $url );
}

function wp_remote_get( $url, $args = array() ) {
	$GLOBALS['wp_stub_http_requests'][] = array( 'method' => 'GET', 'url' => $url, 'args' => $args );

	return wp_stub_http_answer( $url );
}

function wp_stub_http_answer( $url ) {
	$response = $GLOBALS['wp_stub_http_response'];

	return $response instanceof Closure ? $response( $url ) : $response;
}

function wp_remote_retrieve_response_code( $response ) {
	return $response['code'];
}

function wp_remote_retrieve_body( $response ) {
	return $response['body'];
}

function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['wp_stub_filters'][ $tag ][] = array(
		'callback' => $callback,
		'priority' => $priority,
		'args'     => $accepted_args,
	);
	usort(
		$GLOBALS['wp_stub_filters'][ $tag ],
		static function ( $a, $b ) {
			return $a['priority'] <=> $b['priority'];
		}
	);

	return true;
}

function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
	return add_filter( $tag, $callback, $priority, $accepted_args );
}

function has_filter( $tag ) {
	return ! empty( $GLOBALS['wp_stub_filters'][ $tag ] );
}

function apply_filters( $tag, $value, ...$args ) {
	foreach ( $GLOBALS['wp_stub_filters'][ $tag ] ?? array() as $hook ) {
		$all   = array_merge( array( $value ), $args );
		$value = call_user_func_array( $hook['callback'], array_slice( $all, 0, max( 1, $hook['args'] ) ) );
	}

	return $value;
}

function do_action( $tag, ...$args ) {
	foreach ( $GLOBALS['wp_stub_filters'][ $tag ] ?? array() as $hook ) {
		call_user_func_array( $hook['callback'], array_slice( $args, 0, max( 0, $hook['args'] ) ) );
	}
}

function get_option( $name, $default_value = false ) {
	return array_key_exists( $name, $GLOBALS['wp_stub_options'] ) ? $GLOBALS['wp_stub_options'][ $name ] : $default_value;
}

function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['wp_stub_options'][ $name ] = $value;

	return true;
}

function delete_option( $name ) {
	unset( $GLOBALS['wp_stub_options'][ $name ] );

	return true;
}

function get_transient( $name ) {
	return $GLOBALS['wp_stub_transients'][ $name ] ?? false;
}

function set_transient( $name, $value, $expiration = 0 ) {
	$GLOBALS['wp_stub_transients'][ $name ]    = $value;
	$GLOBALS['wp_stub_transient_ttl'][ $name ] = $expiration;

	return true;
}

function delete_transient( $name ) {
	unset( $GLOBALS['wp_stub_transients'][ $name ] );

	return true;
}

function current_user_can( $capability ) {
	return true;
}

function get_current_screen() {
	return (object) array( 'id' => $GLOBALS['wp_stub_screen'] );
}

function wp_date( $format, $timestamp = null ) {
	return gmdate( $format, $timestamp );
}

function number_format_i18n( $number ) {
	return number_format( $number );
}

function esc_html_e( $text, $domain = 'default' ) {
	echo esc_html( $text );
}

function admin_url( $path = '' ) {
	return 'https://example.test/wp-admin/' . $path;
}

function add_query_arg( $key, $value = null, $url = '' ) {
	if ( is_array( $key ) ) {
		$url = $value;
	} else {
		$key = array( $key => $value );
	}

	return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . http_build_query( $key );
}

function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}

function wp_nonce_field( $action = -1 ) {
	echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( 'nonce-' . $action ) . '">';
}

function add_settings_error( $setting, $code, $message, $type = 'error' ) {
	$GLOBALS['wp_stub_settings_errors'][] = $message;
}

function settings_fields( $group ) {
}

function submit_button() {
}

function checked( $checked ) {
	echo $checked ? 'checked' : '';
}

function selected( $selected, $current ) {
	echo $selected === $current ? 'selected' : '';
}

function __( $text, $domain = 'default' ) {
	return $text;
}

function esc_html__( $text, $domain = 'default' ) {
	return $text;
}

function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}

function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}

function esc_url( $url ) {
	return (string) $url;
}

function sanitize_text_field( $str ) {
	return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $str ) ) );
}

function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}

function absint( $maybeint ) {
	return abs( (int) $maybeint );
}

function sanitize_email( $email ) {
	return (string) $email;
}

function wp_unslash( $value ) {
	if ( is_array( $value ) ) {
		return array_map( 'wp_unslash', $value );
	}

	return is_string( $value ) ? stripslashes( $value ) : $value;
}

function wp_json_encode( $data, $options = 0, $depth = 512 ) {
	return json_encode( $data, $options, $depth );
}

function home_url( $path = '' ) {
	return $GLOBALS['wp_stub_home'] . $path;
}

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

/** Contact Form 7: the form being processed, or null. */
function wpcf7_get_current_contact_form() {
	return $GLOBALS['wp_stub_cf7_form'] ?? null;
}

/**
 * Minimal WP_Error: enough for the adapters and their tests.
 */
class WP_Error {

	/** @var array<string, string[]> */
	public $errors = array();

	/** @var array<string, mixed> */
	public $error_data = array();

	public function __construct( $code = '', $message = '', $data = '' ) {
		if ( '' !== $code ) {
			$this->add( $code, $message, $data );
		}
	}

	public function add( $code, $message, $data = '' ) {
		$this->errors[ $code ][] = $message;
		if ( '' !== $data ) {
			$this->error_data[ $code ] = $data;
		}
	}

	public function get_error_code() {
		$codes = array_keys( $this->errors );

		return $codes ? $codes[0] : '';
	}

	public function get_error_message( $code = '' ) {
		if ( '' === $code ) {
			$code = $this->get_error_code();
		}

		return isset( $this->errors[ $code ][0] ) ? $this->errors[ $code ][0] : '';
	}

	public function get_error_data( $code = '' ) {
		if ( '' === $code ) {
			$code = $this->get_error_code();
		}

		return isset( $this->error_data[ $code ] ) ? $this->error_data[ $code ] : null;
	}
}

function is_admin() {
	return false;
}
