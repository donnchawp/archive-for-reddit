// Archive viewer: "Show more", the lightbox and debounced search. Everything else is server-rendered.
( function () {
	'use strict';

	var root = document.querySelector( '.afr' );
	if ( ! root ) {
		return;
	}
	// Long text is clamped only when this script can offer "Show more".
	root.classList.add( 'afr-js' );

	var SEARCH_DELAY = 250;
	var RESTORE_FOCUS = 'afr-search-focus';

	// Search: shortly after typing stops, fetch the results page and swap in everything except the search
	// box, so keys typed meanwhile are never lost to a page reload. Enter still submits the form normally;
	// if fetching fails the form is submitted, and the reloaded page puts the cursor back.
	var search = document.getElementById( 'afr-q' );
	if ( search ) {
		var typing;
		var inflight;
		var swap = function ( doc ) {
			var freshMain = doc.querySelector( '.afr-main' );
			var freshForm = doc.querySelector( '.afr-side .afr-search' );
			if ( ! freshMain || ! freshForm ) {
				return false;
			}
			root.querySelector( '.afr-main' ).replaceWith( document.importNode( freshMain, true ) );
			// The facets and links after the search box carry the new query in their URLs.
			while ( search.form.nextSibling ) {
				search.form.nextSibling.remove();
			}
			for ( var node = freshForm.nextSibling; node; node = node.nextSibling ) {
				search.form.parentNode.appendChild( document.importNode( node, true ) );
			}
			markMore( root );
			return true;
		};
		var submit = function () {
			try {
				sessionStorage.setItem( RESTORE_FOCUS, '1' );
			} catch ( e ) {
				// Storage is off: the page just doesn't refocus the box.
			}
			search.form.submit();
		};
		var refresh = function () {
			var url = new URL( search.form.action, window.location.href );
			var params = new URLSearchParams();
			new FormData( search.form ).forEach( function ( value, name ) {
				if ( '' !== value ) {
					params.append( name, value );
				}
			} );
			url.search = params.toString();
			if ( inflight ) {
				inflight.abort();
			}
			var mine = inflight = new AbortController();
			fetch( url, { credentials: 'same-origin', signal: mine.signal } )
				.then( function ( response ) {
					if ( ! response.ok ) {
						throw new Error( 'HTTP ' + response.status );
					}
					return response.text();
				} )
				.then( function ( html ) {
					if ( mine !== inflight ) {
						return;
					}
					if ( ! swap( new DOMParser().parseFromString( html, 'text/html' ) ) ) {
						throw new Error( 'not a results page' );
					}
					window.history.replaceState( null, '', url );
				} )
				.catch( function ( e ) {
					if ( 'AbortError' !== e.name && mine === inflight ) {
						submit();
					}
				} );
		};
		var update = typeof window.fetch === 'function' ? refresh : submit;
		var clear = search.form.querySelector( '.afr-clear' );
		var showClear = function () {
			if ( clear ) {
				clear.hidden = '' === search.value;
			}
		};
		// The × link and Escape empty the box and show everything at once, keeping the other filters.
		var reset = function () {
			clearTimeout( typing );
			search.value = '';
			showClear();
			search.focus( { preventScroll: true } );
			update();
		};
		search.addEventListener( 'input', function () {
			showClear();
			clearTimeout( typing );
			typing = setTimeout( update, SEARCH_DELAY );
		} );
		search.addEventListener( 'keydown', function ( e ) {
			if ( 'Escape' === e.key && '' !== search.value ) {
				e.preventDefault();
				reset();
			}
		} );
		if ( clear ) {
			clear.addEventListener( 'click', function ( e ) {
				e.preventDefault();
				reset();
			} );
		}
		try {
			if ( sessionStorage.getItem( RESTORE_FOCUS ) ) {
				sessionStorage.removeItem( RESTORE_FOCUS );
				search.focus( { preventScroll: true } );
				search.setSelectionRange( search.value.length, search.value.length );
			}
		} catch ( e ) {
			// Nothing to restore.
		}
	}

	// Show more / Show less.
	root.addEventListener( 'click', function ( e ) {
		var more = e.target.closest( '.afr-more' );
		if ( ! more ) {
			return;
		}
		var body = more.previousElementSibling;
		var clamped = body.classList.toggle( 'afr-clamp' );
		more.textContent = clamped ? more.dataset.more : more.dataset.less;
		more.setAttribute( 'aria-expanded', clamped ? 'false' : 'true' );
	} );
	function markMore( scope ) {
		scope.querySelectorAll( '.afr-more' ).forEach( function ( button ) {
			button.dataset.more = button.textContent;
		} );
	}
	markMore( root );

	// Lightbox.
	var dialog = document.getElementById( 'afr-lightbox' );
	if ( ! dialog || typeof dialog.showModal !== 'function' ) {
		return;
	}
	var current = null; // { images, index, detail }
	var opener = null;

	function el( tag, className, text ) {
		var node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( text ) {
			node.textContent = text;
		}
		return node;
	}

	// Image addresses come from Reddit's data: only http(s) ones (or the site's own) may reach src or href.
	function isSafeUrl( value ) {
		if ( typeof value !== 'string' ) {
			return false;
		}
		if ( /^https?:\/\//i.test( value ) ) {
			return true;
		}
		try {
			var url = new URL( value, window.location.href );
			return url.origin === window.location.origin && /^https?:$/.test( url.protocol );
		} catch ( e ) {
			return false;
		}
	}

	function label( name, fallback ) {
		return dialog.getAttribute( 'data-' + name ) || fallback;
	}

	// Rebuilding the dialog drops focus to <body>, so put it back on the same control (or the first one left).
	function render() {
		var active = document.activeElement;
		var key = dialog.contains( active ) ? active.getAttribute( 'data-act' ) : null;
		var many = current.images.length > 1;

		var lb = el( 'div', 'afr-lb' );
		var stage = el( 'div', 'afr-stage' );
		var img = el( 'img' );
		img.src = current.images[ current.index ];
		img.alt = '';
		img.referrerPolicy = 'no-referrer';
		stage.appendChild( img );
		if ( many ) {
			var prev = el( 'button', 'afr-nav afr-prev', '‹' );
			prev.type = 'button';
			prev.setAttribute( 'data-act', 'prev' );
			prev.setAttribute( 'aria-label', label( 'prev', 'Previous' ) );
			var next = el( 'button', 'afr-nav afr-next', '›' );
			next.type = 'button';
			next.setAttribute( 'data-act', 'next' );
			next.setAttribute( 'aria-label', label( 'next', 'Next' ) );
			stage.appendChild( prev );
			stage.appendChild( next );
			stage.appendChild( el( 'div', 'afr-dots', ( current.index + 1 ) + ' / ' + current.images.length ) );
		}

		var info = el( 'div', 'afr-info' );
		var close = el( 'button', 'afr-close', '×' );
		close.type = 'button';
		close.setAttribute( 'data-act', 'close' );
		close.setAttribute( 'aria-label', label( 'close', 'Close' ) );
		info.appendChild( close );
		info.appendChild( current.detail.cloneNode( true ) );
		var full = info.querySelector( '.afr-full' );
		if ( full ) {
			full.href = current.images[ current.index ];
		}

		lb.appendChild( stage );
		lb.appendChild( info );
		dialog.replaceChildren( lb );

		if ( key !== null ) {
			var same = dialog.querySelector( '[data-act="' + key + '"]' );
			( same || dialog.querySelector( '[data-act]' ) ).focus( { preventScroll: true } );
		}
	}

	function step( delta ) {
		if ( current.images.length < 2 ) {
			return;
		}
		current.index = ( current.index + delta + current.images.length ) % current.images.length;
		render();
	}

	function open( source, index ) {
		var template = source.querySelector( 'template.afr-detail' );
		var images;
		try {
			images = JSON.parse( source.getAttribute( 'data-images' ) );
		} catch ( e ) {
			return;
		}
		images = Array.isArray( images ) ? images.filter( isSafeUrl ) : [];
		if ( ! template || ! images.length ) {
			return;
		}
		opener = document.activeElement;
		current = { images: images, index: index, detail: template.content };
		render();
		dialog.showModal();
		// Focus the close button so keyboard users start inside the dialog.
		dialog.querySelector( '[data-act="close"]' ).focus( { preventScroll: true } );
	}

	dialog.addEventListener( 'click', function ( e ) {
		if ( e.target === dialog ) {
			dialog.close();
			return;
		}
		var button = e.target.closest( '[data-act]' );
		if ( ! button ) {
			return;
		}
		var act = button.getAttribute( 'data-act' );
		if ( 'close' === act ) {
			dialog.close();
		} else {
			step( 'next' === act ? 1 : -1 );
		}
	} );
	dialog.addEventListener( 'close', function () {
		current = null;
		dialog.replaceChildren();
		if ( opener && document.contains( opener ) ) {
			opener.focus( { preventScroll: true } );
		}
	} );
	// The dialog's contents are rebuilt on every step, so the arrow keys are handled on the document.
	document.addEventListener( 'keydown', function ( e ) {
		if ( ! dialog.open || ! current ) {
			return;
		}
		if ( 'ArrowRight' === e.key ) {
			step( 1 );
		} else if ( 'ArrowLeft' === e.key ) {
			step( -1 );
		}
	} );

	root.addEventListener( 'click', function ( e ) {
		var thumb = e.target.closest( '.afr-thumbs img' );
		if ( thumb ) {
			open( thumb.closest( '.afr-card' ), Number( thumb.getAttribute( 'data-k' ) ) );
			return;
		}
		var tile = e.target.closest( '.afr-tile' );
		if ( tile ) {
			open( tile, 0 );
		}
	} );
	// Thumbnails and tiles aren't real buttons, so Enter and Space open them by hand.
	root.addEventListener( 'keydown', function ( e ) {
		if ( ( 'Enter' === e.key || ' ' === e.key ) && e.target.matches( '.afr-thumbs img, .afr-tile' ) ) {
			e.preventDefault();
			e.target.click();
		}
	} );
}() );
