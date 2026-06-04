( function() {
	'use strict';

	function init() {
		var closedStatus  = lhPollsAdmin.closedStatus;
		var closedLabel   = lhPollsAdmin.closedLabel;
		var currentStatus = lhPollsAdmin.currentStatus;

		// WP Statuses plugin uses #wp-statuses-dropdown + Chosen
		// Standard WP classic editor uses #post_status
		var select = document.getElementById( 'wp-statuses-dropdown' )
		          || document.getElementById( 'post_status' );

		if ( ! select ) return;

		// Add Closed option if not already present
		var exists = false;
		for ( var i = 0; i < select.options.length; i++ ) {
			if ( select.options[ i ].value === closedStatus ) {
				exists = true;
				break;
			}
		}

		if ( ! exists ) {
			var opt   = document.createElement( 'option' );
			opt.value = closedStatus;
			opt.text  = closedLabel;
			// WP Statuses expects data-status attribute
			opt.setAttribute( 'data-status', closedStatus );
			select.appendChild( opt );
		}

		// If current status is closed, select it
		if ( currentStatus === closedStatus ) {
			select.value = closedStatus;

			// Update standard WP display span if present
			var span = document.getElementById( 'post-status-display' );
			if ( span ) {
				span.textContent = closedLabel;
			}
		}

		// Trigger Chosen to rebuild if it's active on this select
		if ( typeof jQuery !== 'undefined' && typeof jQuery( select ).trigger === 'function' ) {
			jQuery( select ).trigger( 'chosen:updated' );
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
