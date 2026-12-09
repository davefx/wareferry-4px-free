/* global wf4pxSettings */
( function () {
	'use strict';

	var button = document.getElementById( 'wf4px-test-connection' );
	var result = document.getElementById( 'wf4px-test-connection-result' );

	if ( ! button || ! result || 'undefined' === typeof wf4pxSettings ) {
		return;
	}

	button.addEventListener( 'click', function () {
		var body = new FormData();
		body.append( 'action', wf4pxSettings.action );
		body.append( 'nonce', wf4pxSettings.nonce );

		button.disabled = true;
		result.textContent = wf4pxSettings.testing;
		result.style.color = '';

		fetch( wf4pxSettings.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( json ) {
				result.textContent = json && json.data && json.data.message ? json.data.message : wf4pxSettings.failed;
				result.style.color = json && json.success ? '#007017' : '#b32d2e';
			} )
			.catch( function () {
				result.textContent = wf4pxSettings.failed;
				result.style.color = '#b32d2e';
			} )
			.finally( function () {
				button.disabled = false;
			} );
	} );
}() );
