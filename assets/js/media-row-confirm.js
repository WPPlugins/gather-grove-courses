/**
 * Media → Library, list mode: confirm a permanent delete with the lessons
 * that use the file.
 *
 * MediaUsageNotice::confirm_row_delete() puts the message on the row's
 * "Delete Permanently" link as `data-gather-grove-courses-delete-confirm` (and drops
 * core's generic inline confirm). One delegated listener asks it here.
 */
( function () {
	'use strict';

	document.addEventListener( 'click', function ( event ) {
		var link = event.target && event.target.closest ? event.target.closest( 'a[data-gather-grove-courses-delete-confirm]' ) : null;
		if ( ! link ) {
			return;
		}
		if ( ! window.confirm( link.getAttribute( 'data-gather-grove-courses-delete-confirm' ) ) ) {
			event.preventDefault();
		}
	} );
} )();
