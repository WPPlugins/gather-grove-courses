/**
 * Media Library: say WHICH lessons break before a file is permanently deleted.
 *
 * Core's prompt is "You are about to permanently delete this item" — nothing
 * about the students watching it. Each attachment the media grid loads carries
 * `gatherGroveCoursesUsage` (MediaUsageNotice::add_usage_to_js): the lessons whose
 * blocks point at the file. When it is non-empty, the confirm core already
 * shows is rewritten to list them.
 *
 * 🔑 No second dialog and no reimplemented delete. Core reads
 * `wp.media.view.l10n.warnDelete` / `warnBulkDelete` at click time, so this
 * swaps the text for the duration of the click (single) or keeps it in step
 * with the grid selection (bulk), and core's own handler does the rest.
 */
( function ( $, media, config ) {
	'use strict';

	if ( ! media || ! media.view || ! media.view.l10n || ! config ) {
		return;
	}

	var l10n = media.view.l10n;
	var i18n = config.i18n || {};
	var defaults = {
		warnDelete: l10n.warnDelete,
		warnBulkDelete: l10n.warnBulkDelete,
	};

	function usageOf( model ) {
		var usage = model && model.get ? model.get( 'gatherGroveCoursesUsage' ) : null;
		return Array.isArray( usage ) ? usage : [];
	}

	function fileName( model ) {
		return model.get( 'filename' ) || model.get( 'title' ) || '';
	}

	function lines( usage ) {
		return usage.map( function ( label ) {
			return '  • ' + label;
		} ).join( '\n' );
	}

	function singleMessage( model ) {
		var usage = usageOf( model );
		if ( ! usage.length ) {
			return null;
		}
		return String( i18n.single || '' ).replace( '%1$s', fileName( model ) ).replace( '%2$s', lines( usage ) );
	}

	function bulkMessage( models ) {
		var blocks = [];
		models.forEach( function ( model ) {
			var usage = usageOf( model );
			if ( usage.length ) {
				blocks.push( fileName( model ) + '\n' + lines( usage ) );
			}
		} );
		if ( ! blocks.length ) {
			return null;
		}
		return String( i18n.bulk || '' ).replace( '%s', blocks.join( '\n\n' ) );
	}

	// Single file: the Attachment Details panel (grid modal, Edit Media modal,
	// and the sidebar of any media picker — including the course builder's).
	var Details = media.view.Attachment && media.view.Attachment.Details;
	if ( Details && Details.prototype.deleteAttachment ) {
		var original = Details.prototype.deleteAttachment;
		Details.prototype.deleteAttachment = function () {
			var message = singleMessage( this.model );
			if ( ! message ) {
				return original.apply( this, arguments );
			}
			l10n.warnDelete = message;
			try {
				return original.apply( this, arguments );
			} finally {
				l10n.warnDelete = defaults.warnDelete;
			}
		};
	}

	// Bulk: the grid's "Delete permanently" buttons read warnBulkDelete when
	// clicked, so keep it describing whatever is selected right now.
	function watchSelection( frame ) {
		var state = frame && frame.state ? frame.state() : null;
		var selection = state && state.get ? state.get( 'selection' ) : null;
		if ( ! selection || ! selection.on ) {
			return;
		}
		var update = function () {
			l10n.warnBulkDelete = bulkMessage( selection.models || [] ) || defaults.warnBulkDelete;
		};
		selection.on( 'add remove reset', update );
		update();
	}

	// ⚠ upload.php enqueues media-grid.js AFTER wp_enqueue_media(), so its
	// ready callback (which builds `wp.media.frame`) is queued behind this
	// one. Wait one tick for it.
	$( function () {
		window.setTimeout( function () {
			watchSelection( media.frame );
		}, 0 );
	} );
}( window.jQuery, window.wp && window.wp.media, window.gatherGroveCoursesMediaUsage ) );
