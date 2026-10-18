/**
 * gg-chart — core's wrapper over the bundled Chart.js (reports-hub spec §4.9).
 *
 * Mounts every `<canvas data-gg-chart="{…}">` the server rendered. The JSON is
 * built by Reports\Renderer: { type, labels, lines: [ { label, format, values,
 * prior } ], currency, priorLabel }. Colours come from the design tokens at
 * runtime (getComputedStyle), so a chart follows the studio's brand and the
 * hub's light or dark scheme without a second source of truth; the studio's
 * chart colour (brand settings) arrives as --gg-reports-chart-primary.
 *
 * Exposes window.ggChart = { mount, mountAll, destroy, format, palette, toPng }.
 * No build step; ships as-is.
 */
( function () {
	'use strict';

	if ( window.ggChart ) {
		return;
	}

	var config = window.ggChartConfig || {};
	var instances = [];

	var FALLBACK = [ '#254032', '#8eb18c', '#c4a484', '#527591', '#c68e17', '#d8a7b1' ];

	/**
	 * A CSS custom property's value on an element, or a fallback.
	 */
	function cssVar( el, name, fallback ) {
		try {
			var value = window.getComputedStyle( el ).getPropertyValue( name );
			value = value ? String( value ).trim() : '';
			return value || fallback;
		} catch ( e ) {
			return fallback;
		}
	}

	/**
	 * A colour with an alpha (two hex digits), when it is a hex colour; any
	 * other colour syntax is returned as it is.
	 */
	function alpha( color, hex ) {
		var c = String( color || '' ).trim();
		if ( /^#[0-9a-f]{3}$/i.test( c ) ) {
			c = '#' + c[ 1 ] + c[ 1 ] + c[ 2 ] + c[ 2 ] + c[ 3 ] + c[ 3 ];
		}
		return /^#[0-9a-f]{6}$/i.test( c ) ? c + hex : c;
	}

	/**
	 * The series colours for an element: the chart colour, then five more.
	 */
	function palette( el ) {
		var out = [];
		out.push( cssVar( el, '--gg-reports-chart-primary', config.color || cssVar( el, '--gg-color-primary', FALLBACK[ 0 ] ) ) );
		for ( var i = 2; i <= 6; i++ ) {
			out.push( cssVar( el, '--gg-reports-series-' + i, FALLBACK[ i - 1 ] ) );
		}
		return out;
	}

	/**
	 * A number the way the hub writes it (catalog §9.5): currency with cents
	 * only under 100, counts grouped, one decimal only under 10%, and
	 * abbreviated above 10,000 when `compact` (axis ticks).
	 */
	function format( value, kind, opts ) {
		opts = opts || {};
		if ( null === value || undefined === value || '' === value || isNaN( Number( value ) ) ) {
			return '—';
		}

		var n = Number( value );
		var abs = Math.abs( n );
		var locale = opts.locale || config.locale || undefined;
		var compact = !! opts.compact && abs >= 10000;

		// Compact the way Reports\Format does: "12.4K", "184K", "1.2M".
		var suffix = '';
		var digits = 0;
		if ( compact ) {
			var big = abs >= 1000000;
			var scaled = big ? n / 1000000 : n / 1000;
			digits = Math.abs( scaled ) < ( big ? 10 : 100 ) ? 1 : 0;
			n = Math.round( scaled * Math.pow( 10, digits ) ) / Math.pow( 10, digits );
			suffix = big ? 'M' : 'K';
		}

		try {
			if ( 'currency' === kind ) {
				return new Intl.NumberFormat( locale, {
					style: 'currency',
					currency: opts.currency || config.currency || 'USD',
					// An axis tick never shows cents; a tooltip does under 100.
					minimumFractionDigits: compact || opts.axis || abs >= 100 ? 0 : 2,
					maximumFractionDigits: compact ? digits : opts.axis || abs >= 100 ? 0 : 2,
				} ).format( n ) + suffix;
			}
			if ( 'percent' === kind ) {
				var decimals = abs < 10 && Math.round( abs * 10 ) !== Math.round( abs ) * 10 ? 1 : 0;
				return new Intl.NumberFormat( locale, {
					minimumFractionDigits: decimals,
					maximumFractionDigits: decimals,
				} ).format( n ) + '%';
			}
			if ( 'duration' === kind ) {
				var minutes = Math.round( n / 60 );
				return minutes < 60 ? minutes + ' min' : Math.round( minutes / 6 ) / 10 + ' h';
			}
			return new Intl.NumberFormat( locale, {
				maximumFractionDigits: compact ? digits : 0,
			} ).format( n ) + suffix;
		} catch ( e ) {
			return String( n );
		}
	}

	/**
	 * The Chart.js configuration for one canvas's data.
	 */
	function build( data, el ) {
		var colors = palette( el );
		var muted = cssVar( el, '--gg-reports-muted', '#8a857a' );
		var grid = cssVar( el, '--gg-reports-grid', 'rgba(28, 26, 22, 0.08)' );
		var text = cssVar( el, '--gg-reports-text', '#2c2a26' );
		var type = 'bar' === data.type ? 'bar' : 'line';
		var lines = Array.isArray( data.lines ) ? data.lines : [];
		var opts = { currency: data.currency, locale: config.locale };
		var datasets = [];

		lines.forEach( function ( line, i ) {
			var color = colors[ i % colors.length ];
			datasets.push( {
				label: line.label,
				data: line.values || [],
				ggFormat: line.format,
				borderColor: color,
				backgroundColor: 'bar' === type ? color : alpha( color, '1f' ),
				borderWidth: 2,
				pointRadius: 0,
				pointHitRadius: 8,
				tension: 0.3,
				cubicInterpolationMode: 'monotone',
				fill: 'line' === type && 1 === lines.length,
			} );
			if ( Array.isArray( line.prior ) ) {
				datasets.push( {
					label: line.label + ' (' + ( data.priorLabel || ( config.i18n && config.i18n.prior ) || '' ) + ')',
					data: line.prior,
					ggFormat: line.format,
					borderColor: muted,
					backgroundColor: 'bar' === type ? alpha( muted, '66' ) : 'transparent',
					borderDash: [ 6, 4 ],
					borderWidth: 1.5,
					pointRadius: 0,
					pointHitRadius: 8,
					tension: 0.3,
					cubicInterpolationMode: 'monotone',
					fill: false,
				} );
			}
		} );

		var axisFormat = lines.length ? lines[ 0 ].format : 'count';

		return {
			type: type,
			data: { labels: data.labels || [], datasets: datasets },
			options: {
				responsive: true,
				maintainAspectRatio: false,
				animation: false,
				interaction: { mode: 'index', intersect: false },
				plugins: {
					legend: {
						display: datasets.length > 1,
						labels: { color: text, boxWidth: 12, usePointStyle: true },
					},
					tooltip: {
						callbacks: {
							label: function ( ctx ) {
								return ' ' + ctx.dataset.label + ': ' + format( ctx.parsed.y, ctx.dataset.ggFormat, opts );
							},
						},
					},
				},
				scales: {
					x: { grid: { display: false }, ticks: { color: muted, maxRotation: 0, autoSkip: true } },
					y: {
						beginAtZero: true,
						grid: { color: grid },
						border: { display: false },
						ticks: {
							color: muted,
							callback: function ( value ) {
								return format( value, axisFormat, { currency: opts.currency, locale: opts.locale, compact: true, axis: true } );
							},
						},
					},
				},
			},
		};
	}

	/**
	 * Mount (or re-mount) one canvas. Returns the chart, or null.
	 */
	function mount( canvas ) {
		if ( ! canvas || 'function' !== typeof window.Chart ) {
			return null;
		}

		var data;
		try {
			data = JSON.parse( canvas.getAttribute( 'data-gg-chart' ) || '{}' );
		} catch ( e ) {
			return null;
		}

		destroy( canvas );

		var chart = new window.Chart( canvas, build( data, canvas ) );
		instances.push( { canvas: canvas, chart: chart } );
		canvas.setAttribute( 'data-gg-chart-mounted', '1' );

		return chart;
	}

	/**
	 * Destroy the chart on a canvas, if any.
	 */
	function destroy( canvas ) {
		instances = instances.filter( function ( entry ) {
			if ( entry.canvas !== canvas ) {
				return true;
			}
			if ( entry.chart && 'function' === typeof entry.chart.destroy ) {
				entry.chart.destroy();
			}
			return false;
		} );
	}

	/**
	 * Mount every unmounted chart canvas under a root.
	 */
	function mountAll( root ) {
		var nodes = ( root || document ).querySelectorAll( 'canvas[data-gg-chart]:not([data-gg-chart-mounted])' );
		var out = [];
		Array.prototype.forEach.call( nodes, function ( canvas ) {
			var chart = mount( canvas );
			if ( chart ) {
				out.push( chart );
			}
		} );
		return out;
	}

	/**
	 * Download the chart on a canvas as a PNG ("Export PNG", spec §4.9).
	 */
	function toPng( canvas, filename ) {
		var entry = instances.filter( function ( e ) {
			return e.canvas === canvas;
		} )[ 0 ];
		if ( ! entry || 'function' !== typeof entry.chart.toBase64Image ) {
			return false;
		}

		var link = document.createElement( 'a' );
		link.href = entry.chart.toBase64Image( 'image/png', 1 );
		link.download = ( filename || 'chart' ) + '.png';
		document.body.appendChild( link );
		link.click();
		link.remove();

		return true;
	}

	window.ggChart = {
		mount: mount,
		mountAll: mountAll,
		destroy: destroy,
		format: format,
		palette: palette,
		build: build,
		alpha: alpha,
		toPng: toPng,
	};
} )();
