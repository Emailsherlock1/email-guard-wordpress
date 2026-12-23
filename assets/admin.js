/**
 * Settings screen helper: the connection test button and the account card it
 * refreshes.
 */
( function () {
	'use strict';

	document.addEventListener( 'DOMContentLoaded', function () {
		var button = document.getElementById( 'hostsherlock-email-guard-test-button' );
		var result = document.getElementById( 'hostsherlock-email-guard-test-result' );
		if ( ! button || ! result || 'undefined' === typeof window.hostsherlockEmailGuard ) {
			return;
		}

		function showAccount( account ) {
			var card = document.getElementById( 'hostsherlock-email-guard-account' );
			if ( ! card ) {
				return;
			}
			card.querySelectorAll( '[data-field]' ).forEach( function ( field ) {
				field.textContent = account[ field.getAttribute( 'data-field' ) ] || '';
			} );
			card.hidden = false;
		}

		button.addEventListener( 'click', function () {
			var config = window.hostsherlockEmailGuard;
			var apiKey = document.getElementById( 'hostsherlock-email-guard-api-key' );
			var siteKey = document.getElementById( 'hostsherlock-email-guard-site-key' );

			button.disabled = true;
			result.textContent = config.testing;
			result.style.color = '';

			var body = new URLSearchParams();
			body.append( 'action', config.action );
			body.append( 'nonce', config.nonce );
			body.append( 'api_key', apiKey ? apiKey.value : '' );
			body.append( 'site_key', siteKey ? siteKey.value : '' );

			fetch( config.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: body.toString()
			} )
				.then( function ( response ) {
					return response.json();
				} )
				.then( function ( payload ) {
					var ok = payload && payload.success;
					var message = payload && payload.data && payload.data.message ? payload.data.message : config.failed;
					result.textContent = message;
					result.style.color = ok ? '#00a32a' : '#d63638';
					if ( ok && payload.data.account ) {
						showAccount( payload.data.account );
					}
				} )
				.catch( function () {
					result.textContent = config.failed;
					result.style.color = '#d63638';
				} )
				.finally( function () {
					button.disabled = false;
				} );
		} );
	} );
}() );
