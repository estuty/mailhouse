/**
 * Admin behaviour: the test email button, the panel switchers, the
 * dashboard's period picker and its charts.
 *
 * Plain DOM, no build step, no jQuery dependency beyond what WordPress
 * already loads elsewhere.
 */
( function () {
	'use strict';

	document.addEventListener( 'DOMContentLoaded', function () {
		testEmail();
		mailerPanels();
		typePanels();
		smtpPresets();
		imagePicker();
		customDates();
		charts();
		copyButtons();
		sendingSpeed();
	} );

	/**
	 * A button that copies the text of the box it names, such as the
	 * connection log for a support request. Where the clipboard cannot be
	 * written, the text is selected instead, for Ctrl+C.
	 */
	function copyButtons() {
		document.querySelectorAll( '[data-mailhouse-copy]' ).forEach( function ( button ) {
			var box = document.getElementById( button.getAttribute( 'data-mailhouse-copy' ) );

			if ( ! box ) {
				return;
			}

			var label = button.textContent;

			var done = function () {
				button.textContent = button.getAttribute( 'data-mailhouse-copied' ) || label;
				window.setTimeout( function () {
					button.textContent = label;
				}, 2000 );
			};

			var fallback = function () {
				box.focus();
				box.select();

				try {
					if ( document.execCommand( 'copy' ) ) {
						done();
					}
				} catch ( e ) {
					// Selected, at least: Ctrl+C does the rest.
				}
			};

			button.addEventListener( 'click', function () {
				if ( navigator.clipboard && window.isSecureContext ) {
					navigator.clipboard.writeText( box.value ).then( done, fallback );
				} else {
					fallback();
				}
			} );
		} );
	}

	/**
	 * Show the From and To dates only while "Custom dates" is chosen.
	 * Without the script they are simply always there.
	 */
	function customDates() {
		var select = document.getElementById( 'mailhouse-range' );
		var dates  = document.querySelector( '.mailhouse-filters__custom' );

		if ( ! select || ! dates ) {
			return;
		}

		var update = function () {
			dates.hidden = 'custom' !== select.value;
		};

		select.addEventListener( 'change', update );
		update();
	}

	var SVG = 'http://www.w3.org/2000/svg';

	/**
	 * Draw every chart on the page from the numbers it carries.
	 *
	 * The table beside each chart holds the same numbers and is open until
	 * the drawing is in place, so nothing depends on this having run.
	 */
	function charts() {
		var plots = document.querySelectorAll( '.mailhouse-chart__plot[data-chart]' );

		Array.prototype.forEach.call( plots, function ( plot ) {
			var data;

			try {
				data = JSON.parse( plot.getAttribute( 'data-chart' ) );
			} catch ( e ) {
				return;
			}

			if ( ! data || ! data.series || ! data.series.length || ! data.labels.length ) {
				return;
			}

			var figure  = plot.closest( '.mailhouse-chart' );
			var title   = figure ? figure.querySelector( '.mailhouse-chart__title' ) : null;
			var details = figure ? figure.querySelector( '.mailhouse-chart__table' ) : null;
			var width   = 0;

			var redraw = function () {
				if ( plot.clientWidth && plot.clientWidth !== width ) {
					width = plot.clientWidth;
					line( plot, data, title ? title.textContent : '' );
				}
			};

			redraw();

			if ( details && plot.querySelector( 'svg' ) ) {
				details.open = false;
			}

			if ( window.ResizeObserver ) {
				new window.ResizeObserver( redraw ).observe( plot );
			} else {
				window.addEventListener( 'resize', redraw );
			}
		} );
	}

	/**
	 * A number in the site's language: 1,234, or 12K on an axis that
	 * reaches ten thousand.
	 *
	 * @param {number}  value   Number.
	 * @param {boolean} compact Shorten large numbers.
	 * @return {string} Formatted.
	 */
	function format( value, compact ) {
		var locale = ( window.mailhouseAdmin && window.mailhouseAdmin.locale ) || undefined;

		try {
			return new Intl.NumberFormat( locale, compact ? { notation: 'compact', maximumFractionDigits: 1 } : {} ).format( value );
		} catch ( e ) {
			return String( value );
		}
	}

	/**
	 * A round top for the value axis, and the step between its lines.
	 *
	 * @param {number} max Largest value.
	 * @return {{top:number,step:number}} Axis.
	 */
	function niceAxis( max ) {
		if ( max <= 4 ) {
			return { top: 4, step: 1 };
		}

		var rough = max / 4;
		var power = Math.pow( 10, Math.floor( Math.log10( rough ) ) );
		var steps = [ 1, 2, 2.5, 5, 10 ];
		var step  = power;

		for ( var i = 0; i < steps.length; i++ ) {
			if ( steps[ i ] * power >= rough ) {
				step = steps[ i ] * power;
				break;
			}
		}

		step = Math.max( 1, Math.ceil( step ) );

		return { top: Math.ceil( max / step ) * step, step: step };
	}

	/**
	 * Make an SVG element.
	 *
	 * @param {string} name  Tag.
	 * @param {Object} attrs Attributes.
	 * @return {Element} Element.
	 */
	function el( name, attrs ) {
		var node = document.createElementNS( SVG, name );

		Object.keys( attrs || {} ).forEach( function ( key ) {
			node.setAttribute( key, attrs[ key ] );
		} );

		return node;
	}

	/**
	 * Draw one line chart into a container, replacing what was there.
	 *
	 * @param {Element} plot  Container.
	 * @param {Object}  data  labels, long, series[ { label, colour, values } ].
	 * @param {string}  title What the chart shows.
	 */
	function line( plot, data, title ) {
		var count   = data.labels.length;
		var width   = Math.max( 240, plot.clientWidth );
		var height  = width < 480 ? 200 : 240;
		var max     = 0;

		data.series.forEach( function ( one ) {
			one.values.forEach( function ( value ) {
				max = Math.max( max, value );
			} );
		} );

		var axis    = niceAxis( max );
		var compact = axis.top >= 10000;
		var widest  = format( axis.top, compact ).length;
		var left    = 12 + widest * 7;
		var right   = 12;
		var top     = 12;
		var bottom  = 28;
		var innerW  = width - left - right;
		var innerH  = height - top - bottom;

		var x = function ( i ) {
			return left + ( count > 1 ? ( i * innerW ) / ( count - 1 ) : innerW / 2 );
		};

		var y = function ( value ) {
			return top + innerH - ( value / axis.top ) * innerH;
		};

		plot.textContent = '';

		var svg = el( 'svg', {
			width: width,
			height: height,
			viewBox: '0 0 ' + width + ' ' + height,
			role: 'img',
			tabindex: '0',
			focusable: 'true',
			class: 'mailhouse-chart__svg',
			'aria-label': ( window.mailhouseAdmin && window.mailhouseAdmin.chart ? window.mailhouseAdmin.chart : '%s' ).replace( '%s', title )
		} );

		// The value axis: hairlines and round numbers.
		for ( var tick = 0; tick <= axis.top; tick += axis.step ) {
			svg.appendChild( el( 'line', {
				x1: left,
				x2: width - right,
				y1: y( tick ),
				y2: y( tick ),
				class: tick === 0 ? 'mailhouse-chart__baseline' : 'mailhouse-chart__grid'
			} ) );

			var label = el( 'text', { x: left - 8, y: y( tick ) + 4, 'text-anchor': 'end', class: 'mailhouse-chart__tick' } );

			label.textContent = format( tick, compact );
			svg.appendChild( label );
		}

		// The time axis: as many names as fit without touching.
		var room  = Math.max( 1, Math.floor( innerW / 72 ) );
		var every = Math.max( 1, Math.ceil( count / room ) );

		for ( var i = 0; i < count; i += every ) {
			var name = el( 'text', {
				x: x( i ),
				y: height - 8,
				'text-anchor': count === 1 ? 'middle' : ( i === 0 ? 'start' : 'middle' ),
				class: 'mailhouse-chart__tick'
			} );

			name.textContent = data.labels[ i ];
			svg.appendChild( name );
		}

		// The lines, each ending on a dot.
		data.series.forEach( function ( one ) {
			var points = one.values.map( function ( value, at ) {
				return x( at ).toFixed( 1 ) + ',' + y( value ).toFixed( 1 );
			} );

			svg.appendChild( el( 'path', {
				d: 'M' + points.join( 'L' ),
				fill: 'none',
				stroke: one.colour,
				'stroke-width': 2,
				'stroke-linejoin': 'round',
				'stroke-linecap': 'round'
			} ) );

			svg.appendChild( el( 'circle', {
				cx: x( count - 1 ),
				cy: y( one.values[ count - 1 ] ),
				r: 4,
				fill: one.colour,
				class: 'mailhouse-chart__dot'
			} ) );
		} );

		// What the pointer or the arrow keys point at.
		var cross = el( 'line', { y1: top, y2: top + innerH, class: 'mailhouse-chart__cross', visibility: 'hidden' } );
		var marks = data.series.map( function ( one ) {
			return el( 'circle', { r: 4, fill: one.colour, class: 'mailhouse-chart__dot', visibility: 'hidden' } );
		} );

		svg.appendChild( cross );
		marks.forEach( function ( mark ) {
			svg.appendChild( mark );
		} );

		var tip = document.createElement( 'div' );

		tip.className = 'mailhouse-chart__tip';
		tip.hidden    = true;
		tip.setAttribute( 'role', 'status' );
		tip.setAttribute( 'aria-live', 'polite' );

		plot.appendChild( svg );
		plot.appendChild( tip );

		var current = -1;

		var show = function ( index ) {
			current = Math.max( 0, Math.min( count - 1, index ) );

			var at = x( current );

			cross.setAttribute( 'x1', at );
			cross.setAttribute( 'x2', at );
			cross.setAttribute( 'visibility', 'visible' );

			marks.forEach( function ( mark, s ) {
				mark.setAttribute( 'cx', at );
				mark.setAttribute( 'cy', y( data.series[ s ].values[ current ] ) );
				mark.setAttribute( 'visibility', 'visible' );
			} );

			tip.textContent = '';

			var head = document.createElement( 'div' );

			head.className   = 'mailhouse-chart__tip-head';
			head.textContent = data.long[ current ] || data.labels[ current ];
			tip.appendChild( head );

			data.series.forEach( function ( one ) {
				var row   = document.createElement( 'div' );
				var key   = document.createElement( 'span' );
				var value = document.createElement( 'strong' );
				var name  = document.createElement( 'span' );

				row.className       = 'mailhouse-chart__tip-row';
				key.className       = 'mailhouse-chart__tip-key';
				key.style.background = one.colour;
				value.textContent   = format( one.values[ current ], false );
				name.textContent    = one.label;

				row.appendChild( key );
				row.appendChild( value );
				row.appendChild( name );
				tip.appendChild( row );
			} );

			tip.hidden = false;

			// Beside the line, on whichever side has room.
			var tipWidth = tip.offsetWidth;
			var place    = at + 12 + tipWidth > width ? at - 12 - tipWidth : at + 12;

			tip.style.left = Math.max( 0, place ) + 'px';
			tip.style.top  = top + 'px';
		};

		var hide = function () {
			cross.setAttribute( 'visibility', 'hidden' );
			marks.forEach( function ( mark ) {
				mark.setAttribute( 'visibility', 'hidden' );
			} );
			tip.hidden = true;
		};

		svg.addEventListener( 'pointermove', function ( event ) {
			var box   = svg.getBoundingClientRect();
			var along = event.clientX - box.left - left;

			show( count > 1 ? Math.round( ( along / innerW ) * ( count - 1 ) ) : 0 );
		} );

		svg.addEventListener( 'pointerleave', function () {
			if ( document.activeElement !== svg ) {
				hide();
			}
		} );

		svg.addEventListener( 'focus', function () {
			show( current < 0 ? count - 1 : current );
		} );

		svg.addEventListener( 'blur', hide );

		svg.addEventListener( 'keydown', function ( event ) {
			var moves = { ArrowLeft: -1, ArrowRight: 1 };

			if ( moves[ event.key ] ) {
				show( current + moves[ event.key ] );
			} else if ( 'Home' === event.key ) {
				show( 0 );
			} else if ( 'End' === event.key ) {
				show( count - 1 );
			} else if ( 'Escape' === event.key ) {
				hide();
				return;
			} else {
				return;
			}

			event.preventDefault();
		} );
	}

	/**
	 * Wire up the "send test" button wherever one appears.
	 */
	function testEmail() {
		var button = document.getElementById( 'mailhouse-send-test' );

		if ( ! button ) {
			return;
		}

		var field  = document.getElementById( 'mailhouse-test' );
		var result = document.querySelector( '.mailhouse-test-result' );

		button.addEventListener( 'click', function () {
			if ( ! field || ! field.value ) {
				return;
			}

			var body = new FormData();

			body.append( 'action', 'mailhouse_test_email' );
			body.append( 'nonce', button.getAttribute( 'data-nonce' ) );
			body.append( 'email', field.value );

			if ( button.getAttribute( 'data-post' ) ) {
				body.append( 'post', button.getAttribute( 'data-post' ) );
			}

			button.disabled = true;
			show( result, mailhouseAdmin.sending, '' );

			window.fetch( mailhouseAdmin.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				body: body
			} )
				.then( function ( response ) {
					return response.json();
				} )
				.then( function ( json ) {
					var message = json && json.data && json.data.message ? json.data.message : '';

					show( result, message, json && json.success ? 'ok' : 'error' );
				} )
				.catch( function () {
					show( result, mailhouseAdmin.failed, 'error' );
				} )
				.then( function () {
					button.disabled = false;
				} );
		} );
	}

	/**
	 * Print a result message.
	 *
	 * @param {Element} target Where to put it.
	 * @param {string}  text   Message.
	 * @param {string}  state  ok, error, or empty while in flight.
	 */
	function show( target, text, state ) {
		if ( ! target ) {
			return;
		}

		target.textContent = text;
		target.className   = 'mailhouse-test-result' + ( state ? ' is-' + state : '' );
	}

	/**
	 * Show the settings for every transport in use: the main one, the
	 * backup, and the newsletter one. The backup and newsletter pickers sit
	 * on the same tab, so their settings appear under the main list.
	 */
	function mailerPanels() {
		var select = document.getElementById( 'mailhouse-mailer' );

		if ( ! select ) {
			return;
		}

		var panels  = document.querySelectorAll( '.mailhouse-mailer-panel' );
		var others  = document.querySelectorAll( '.mailhouse-provider-select' );
		var update  = function () {
			var wanted = [ select.value ];

			Array.prototype.forEach.call( others, function ( other ) {
				if ( other.value ) {
					wanted.push( other.value );
				}
			} );

			Array.prototype.forEach.call( panels, function ( panel ) {
				panel.style.display = wanted.indexOf( panel.getAttribute( 'data-mailer' ) ) !== -1 ? '' : 'none';
			} );
		};

		select.addEventListener( 'change', update );

		Array.prototype.forEach.call( others, function ( other ) {
			other.addEventListener( 'change', update );
		} );

		update();
	}

	/**
	 * Fill in the SMTP server details for a well-known provider.
	 */
	function smtpPresets() {
		var preset = document.getElementById( 'mailhouse-smtp_preset' );

		if ( ! preset ) {
			return;
		}

		var presets = {
			gmail: [ 'smtp.gmail.com', 587, 'tls' ],
			microsoft: [ 'smtp.office365.com', 587, 'tls' ],
			outlook: [ 'smtp-mail.outlook.com', 587, 'tls' ],
			zoho: [ 'smtp.zoho.com', 465, 'ssl' ],
			yahoo: [ 'smtp.mail.yahoo.com', 465, 'ssl' ],
			icloud: [ 'smtp.mail.me.com', 587, 'tls' ],
			ses: [ 'email-smtp.us-east-1.amazonaws.com', 587, 'tls' ],
			hostinger: [ 'smtp.hostinger.com', 465, 'ssl' ]
		};

		preset.addEventListener( 'change', function () {
			var values = presets[ preset.value ];

			if ( ! values ) {
				return;
			}

			var host       = document.getElementById( 'mailhouse-smtp_host' );
			var port       = document.getElementById( 'mailhouse-smtp_port' );
			var encryption = document.getElementById( 'mailhouse-smtp_encryption' );
			var auth       = document.getElementById( 'mailhouse-smtp_auth' );

			if ( host ) {
				host.value = values[ 0 ];
			}

			if ( port ) {
				port.value = values[ 1 ];
			}

			if ( encryption ) {
				encryption.value = values[ 2 ];
			}

			if ( auth ) {
				auth.checked = true;
			}
		} );
	}

	/**
	 * The "Choose from Media Library" button next to the logo field.
	 */
	function imagePicker() {
		var buttons = document.querySelectorAll( '.mailhouse-image-pick' );

		Array.prototype.forEach.call( buttons, function ( button ) {
			if ( ! window.wp || ! window.wp.media ) {
				button.style.display = 'none';
				return;
			}

			var frame;

			button.addEventListener( 'click', function () {
				var input   = document.getElementById( button.getAttribute( 'data-target' ) );
				var preview = document.querySelector( '.mailhouse-image-preview[data-for="' + button.getAttribute( 'data-target' ) + '"]' );

				if ( ! frame ) {
					frame = window.wp.media( {
						title: mailhouseAdmin.logo,
						button: { text: mailhouseAdmin.useLogo },
						library: { type: 'image' },
						multiple: false
					} );

					frame.on( 'select', function () {
						var attachment = frame.state().get( 'selection' ).first().toJSON();

						if ( ! input || ! attachment || ! /^https?:\/\//i.test( attachment.url ) ) {
							return;
						}

						input.value = attachment.url;

						if ( preview ) {
							var img = document.createElement( 'img' );

							img.src            = attachment.url;
							img.alt            = '';
							img.style.maxWidth = '240px';
							img.style.height   = 'auto';
							img.style.marginTop = '8px';

							preview.textContent = '';
							preview.appendChild( img );
						}
					} );
				}

				frame.open();
			} );
		} );
	}

	/**
	 * Show only the fields belonging to the selected email type.
	 */
	function typePanels() {
		var select = document.getElementById( 'mailhouse-type' );

		if ( ! select ) {
			return;
		}

		var panels = document.querySelectorAll( '.mailhouse-type-panel' );

		select.addEventListener( 'change', function () {
			Array.prototype.forEach.call( panels, function ( panel ) {
				panel.style.display = panel.getAttribute( 'data-type' ) === select.value ? '' : 'none';
			} );
		} );
	}

	/**
	 * Settings > Newsletter > Sending: say what the speed comes to as it is
	 * typed, the way the page says it when it loads. The sums are
	 * Mailhouse_Pace::reach()'s, and the sentences come with the field.
	 */
	function sendingSpeed() {
		var box = document.querySelector( '[data-mailhouse-rate]' );

		if ( ! box ) {
			return;
		}

		var cell  = box.parentNode;
		var count = cell.querySelector( '.mailhouse-rate-count' );
		var unit  = cell.querySelector( '.mailhouse-rate-unit' );
		var data;

		try {
			data = JSON.parse( box.getAttribute( 'data-mailhouse-rate' ) );
		} catch ( e ) {
			return;
		}

		if ( ! count || ! unit || ! data ) {
			return;
		}

		var format = function ( template, values ) {
			var next = 0;

			return template.replace( /%(?:(\d+)\$)?s/g, function ( match, position ) {
				return position ? values[ position - 1 ] : values[ next++ ];
			} );
		};

		var round = function ( number ) {
			var digits = number >= 10 || Math.floor( number ) === number ? 0 : 1;

			return number.toLocaleString( undefined, { minimumFractionDigits: digits, maximumFractionDigits: digits } );
		};

		var paragraph = function ( text, warning ) {
			var p = document.createElement( 'p' );

			if ( warning ) {
				var strong = document.createElement( 'strong' );

				p.className        = 'mailhouse-rate-warning';
				strong.textContent = text;
				p.appendChild( strong );
			} else {
				p.className   = 'description';
				p.textContent = text;
			}

			return p;
		};

		var update = function () {
			var n      = Math.min( data.max, Math.max( 1, parseInt( count.value, 10 ) || 1 ) );
			var window = data.windows[ unit.value ] || 60;
			var budget = Number( data.budget );
			var avg    = Number( data.average );

			var perMinute = n * 60 / window;
			var cap       = Infinity;
			var limit     = '';

			if ( 'second' === unit.value ) {
				cap   = n * budget * 60 / data.interval;
				limit = 'budget';
			}

			if ( avg > 0 && ( budget / avg ) * 60 / data.interval < cap ) {
				cap   = ( budget / avg ) * 60 / data.interval;
				limit = 'transport';
			}

			box.textContent = '';
			box.appendChild( paragraph( format( data.comes, [ round( perMinute ), round( perMinute * 60 ), round( perMinute * 1440 ) ] ) ) );

			if ( cap < perMinute * 0.999 ) {
				box.appendChild( paragraph( format( 'transport' === limit ? data.slow_no : data.budget_no, [ round( budget ), round( cap ), round( cap * 1440 ) ] ), true ) );
			} else if ( avg > 0 ) {
				box.appendChild( paragraph( data.ok ) );
			}

			box.appendChild( paragraph( avg > 0 ? format( data.timed, [ avg.toLocaleString( undefined, { minimumFractionDigits: avg < 0.1 ? 3 : 2, maximumFractionDigits: avg < 0.1 ? 3 : 2 } ) ] ) : data.untimed ) );
		};

		count.addEventListener( 'input', update );
		unit.addEventListener( 'change', update );
	}
}() );
