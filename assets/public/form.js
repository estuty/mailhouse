/**
 * Progressive enhancement for the signup form.
 *
 * Without this file the form is an ordinary POST that redirects back with a
 * message. With it, the submission happens in place. Nothing here is required
 * for the form to work.
 */
( function () {
	'use strict';

	/**
	 * Give a form a signed timestamp when its page does not carry one.
	 *
	 * Since 1.7.1 a submission without a signed time is turned away. A page
	 * cached before then still has the old form, but loads this file fresh,
	 * so it can fetch the missing field rather than the reader being told to
	 * reload. A form that already has one keeps it: the time it was handed
	 * out is the point of the check.
	 */
	function refreshStamps() {
		var forms = document.querySelectorAll( 'form.mailhouse-form__form' );
		var stale = [];

		Array.prototype.forEach.call( forms, function ( form ) {
			if ( ! form.querySelector( 'input[name="mailhouse_stamp"]' ) ) {
				stale.push( form );
			}
		} );

		if ( ! stale.length || ! window.fetch || ! window.mailhouseForm || ! window.mailhouseForm.stampUrl ) {
			return;
		}

		window.fetch( window.mailhouseForm.stampUrl, { credentials: 'same-origin', cache: 'no-store' } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( json ) {
				if ( ! json || ! json.stamp ) {
					return;
				}

				stale.forEach( function ( form ) {
					setField( form, 'mailhouse_time', json.time );
					setField( form, 'mailhouse_stamp', json.stamp );
				} );
			} )
			.catch( function () {} );
	}

	/**
	 * Set a hidden field, adding it if the form lacks it.
	 *
	 * @param {Element} form  Form.
	 * @param {string}  name  Field name.
	 * @param {string}  value Value.
	 */
	function setField( form, name, value ) {
		var input = form.querySelector( 'input[name="' + name + '"]' );

		if ( ! input ) {
			input      = document.createElement( 'input' );
			input.type = 'hidden';
			input.name = name;
			form.appendChild( input );
		}

		input.value = String( value );
	}

	/**
	 * A CAPTCHA answer is good for one submission. After an in-place submit
	 * the widget needs a fresh one before the form can be sent again.
	 *
	 * @param {Element} form Form.
	 */
	function resetCaptcha( form ) {
		var box = form.querySelector( '.mailhouse-form__captcha' );

		if ( ! box ) {
			return;
		}

		try {
			if ( window.turnstile && box.classList.contains( 'cf-turnstile' ) ) {
				window.turnstile.reset( box );
			} else if ( window.hcaptcha && box.classList.contains( 'h-captcha' ) ) {
				window.hcaptcha.reset();
			} else if ( window.grecaptcha && box.classList.contains( 'g-recaptcha' ) ) {
				window.grecaptcha.reset();
			}
		} catch ( e ) {}
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', refreshStamps );
	} else {
		refreshStamps();
	}

	document.addEventListener( 'submit', function ( event ) {
		var form = event.target;

		if ( ! form.classList || ! form.classList.contains( 'mailhouse-form__form' ) ) {
			return;
		}

		if ( ! window.fetch || ! window.FormData ) {
			return;
		}

		event.preventDefault();

		var wrapper = form.closest( '.mailhouse-form' );
		var button  = form.querySelector( 'button[type="submit"]' );
		var body    = new FormData( form );

		body.append( 'mailhouse_ajax', '1' );

		if ( button ) {
			button.disabled = true;
		}

		window.fetch( form.action, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		} )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( json ) {
				if ( json.redirect && /^https?:\/\//i.test( json.redirect ) ) {
					window.location.href = json.redirect;
					return;
				}

				message( wrapper, form, json.message, json.success );

				if ( json.success ) {
					form.reset();
				}

				resetCaptcha( form );
			} )
			.catch( function () {
				// Whatever went wrong locally, the plain submission still
				// works -- so fall back to it rather than showing an error.
				form.submit();
			} )
			.then( function () {
				if ( button ) {
					button.disabled = false;
				}
			} );
	} );

	/**
	 * Show the response above the form.
	 *
	 * @param {Element} wrapper Form wrapper.
	 * @param {Element} form    The form itself.
	 * @param {string}  text    Message.
	 * @param {boolean} ok      Whether it succeeded.
	 */
	function message( wrapper, form, text, ok ) {
		if ( ! wrapper || ! text ) {
			return;
		}

		var box = wrapper.querySelector( '.mailhouse-form__message' );

		if ( ! box ) {
			box = document.createElement( 'p' );
			box.setAttribute( 'role', 'status' );
			wrapper.insertBefore( box, form );
		}

		box.className   = 'mailhouse-form__message mailhouse-form__message--' + ( ok ? 'ok' : 'error' );
		box.textContent = text;
	}
}() );
