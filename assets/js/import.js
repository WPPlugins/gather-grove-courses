/**
 * Gather Grove Courses — LearnDash migrator (admin).
 *
 * Progressive enhancement for the migration page. The dry-run preview is fully
 * server-rendered; this wires two things:
 *   1. "Download migration plan" → saves the preview payload as a JSON file.
 *   2. "Run migration" → POSTs the selected course ids to the commit endpoint,
 *      then polls the run status and renders a progress bar + final report.
 *
 * Config arrives via wp_localize_script as `gatherGroveCoursesImport`
 * ({ preview, filename, restBase, nonce, i18n }). Vanilla JS, no build step.
 */
( function () {
	'use strict';

	var cfg = window.gatherGroveCoursesImport || {};
	var i18n = cfg.i18n || {};

	wireDownload();
	wireRun();

	function wireDownload() {
		var button = document.getElementById( 'gg-courses-import-download' );
		if ( ! button || ! cfg.preview ) {
			return;
		}

		button.addEventListener( 'click', function () {
			var json = JSON.stringify( cfg.preview, null, 2 );
			var blob = new Blob( [ json ], { type: 'application/json' } );
			var url = window.URL.createObjectURL( blob );
			var link = document.createElement( 'a' );

			link.href = url;
			link.download = cfg.filename || 'learndash-migration-plan.json';
			document.body.appendChild( link );
			link.click();
			document.body.removeChild( link );
			window.URL.revokeObjectURL( url );
		} );
	}

	function wireRun() {
		var runBtn = document.getElementById( 'gg-courses-import-run' );
		var form = document.getElementById( 'gg-courses-import-form' );
		if ( ! runBtn || ! form || ! cfg.restBase ) {
			return;
		}

		var progress = document.getElementById( 'gg-courses-import-progress' );
		var bar = document.getElementById( 'gg-courses-import-progress-bar' );
		var label = progress ? progress.querySelector( '.gg-courses-import-progress__label' ) : null;
		var report = document.getElementById( 'gg-courses-import-report' );

		runBtn.addEventListener( 'click', function () {
			var ids = [].slice.call(
				form.querySelectorAll( 'input[name="course_ids[]"]:checked' )
			).map( function ( cb ) {
				return parseInt( cb.value, 10 );
			} );

			if ( ! ids.length ) {
				window.alert( i18n.noSelection || 'Select at least one course.' );
				return;
			}

			var withPeople = false;
			var peopleEl = document.getElementById( 'gg-courses-import-with-people' );
			if ( peopleEl ) {
				withPeople = peopleEl.checked;
			}

			var cohortIds = [].slice.call(
				form.querySelectorAll( 'input[name="cohort_group_ids[]"]:checked' )
			).map( function ( cb ) {
				return parseInt( cb.value, 10 );
			} );

			runBtn.disabled = true;
			if ( report ) {
				report.hidden = true;
				report.innerHTML = '';
			}
			if ( progress ) {
				progress.hidden = false;
			}
			setBar( 0, ids.length );

			fetch( cfg.restBase + '/import/learndash', {
				method: 'POST',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': cfg.nonce
				},
				body: JSON.stringify( {
					course_ids: ids,
					skip_imported: true,
					with_people: withPeople,
					cohort_group_ids: withPeople ? cohortIds : []
				} )
			} ).then( function ( res ) {
				return res.json();
			} ).then( function ( data ) {
				if ( ! data || ! data.run_id ) {
					fail();
					return;
				}
				poll( data.run_id );
			} ).catch( fail );
		} );

		function poll( runId ) {
			fetch( cfg.restBase + '/import/learndash/status/' + encodeURIComponent( runId ), {
				headers: { 'X-WP-Nonce': cfg.nonce }
			} ).then( function ( res ) {
				return res.json();
			} ).then( function ( status ) {
				if ( ! status || typeof status.total === 'undefined' ) {
					fail();
					return;
				}
				var finished = status.done + status.failed + status.skipped;
				setBar( finished, status.total );
				if ( status.complete ) {
					finish( status );
				} else {
					window.setTimeout( function () {
						poll( runId );
					}, 1500 );
				}
			} ).catch( fail );
		}

		function setBar( finished, total ) {
			if ( bar ) {
				bar.max = total;
				bar.value = finished;
			}
			if ( label ) {
				label.textContent = format( i18n.progress || 'Migrating %1$d of %2$d…', [ finished, total ] );
			}
		}

		function finish( status ) {
			runBtn.disabled = false;
			if ( ! report ) {
				return;
			}
			report.hidden = false;
			report.className = 'notice inline ' + ( status.failed > 0 ? 'notice-warning' : 'notice-success' );

			var html = '<p>' + escapeHtml(
				format( i18n.reportDone || 'Done: %1$d imported, %2$d skipped, %3$d failed.', [ status.done, status.skipped, status.failed ] )
			) + '</p>';

			if ( status.enrollments || status.progress || status.cohorts ) {
				html += '<p>' + escapeHtml(
					format(
						i18n.reportPeople || 'People: %1$d enrolled, %2$d completions, %3$d cohorts.',
						[ status.enrollments || 0, status.progress || 0, status.cohorts || 0 ]
					)
				) + '</p>';
			}

			report.innerHTML = html;
		}

		function fail() {
			runBtn.disabled = false;
			if ( ! report ) {
				return;
			}
			report.hidden = false;
			report.className = 'notice inline notice-error';
			report.innerHTML = '<p>' + escapeHtml( i18n.error || 'Something went wrong.' ) + '</p>';
		}
	}

	function format( template, args ) {
		return String( template ).replace( /%(\d)\$d/g, function ( match, index ) {
			return args[ index - 1 ];
		} );
	}

	function escapeHtml( value ) {
		var node = document.createElement( 'div' );
		node.textContent = String( value );
		return node.innerHTML;
	}
}() );
