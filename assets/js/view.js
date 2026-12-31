/**
 * Jetonomy Interactivity API Store
 * Handles voting, sorting, load-more, and notifications polling
 */
import { store, getContext, getElement } from '@wordpress/interactivity';

/**
 * Custom modal helpers — replace browser alert/confirm/prompt with styled modals.
 * Strings come from window.jetonomyData.i18n (set via wp_localize_script on the
 * `jetonomy-data` handle in class-template-loader.php) with English fallbacks
 * for defense in depth.
 */
const jtModalI18n = () => ( ( typeof window !== 'undefined' && window.jetonomyData && window.jetonomyData.i18n ) || {} );

// Ask the question a button carries in data-confirm. Resolves true when the
// button carries none (the action needs no confirmation).
function confirmButton( btn, opts = {} ) {
	const message = btn.getAttribute( 'data-confirm' );
	return message ? jetonomyConfirm( message, opts ) : Promise.resolve( true );
}

// opts.danger: red confirm button and initial focus on Cancel, so Enter backs
// out of a destructive action. Delegates to the shared toolkit
// (jetonomy-modals.js, which also handles Esc and focus trapping) wherever it
// is loaded; the inline dialog below is only for surfaces without it.
function jetonomyConfirm( message, opts = {} ) {
	if ( 'function' === typeof window.jetonomyConfirm ) {
		return window.jetonomyConfirm( message, opts );
	}
	return new Promise( ( resolve ) => {
		const t = jtModalI18n();
		const overlay = document.createElement( 'div' );
		overlay.className = 'jt-modal-overlay';
		const box = document.createElement( 'div' );
		box.className = 'jt-modal-box';
		const msg = document.createElement( 'p' );
		msg.className = 'jt-modal-msg';
		msg.textContent = message;
		box.appendChild( msg );
		const actions = document.createElement( 'div' );
		actions.className = 'jt-modal-actions';
		const cancelBtn = document.createElement( 'button' );
		cancelBtn.className = 'jt-btn jt-btn-ghost';
		cancelBtn.textContent = opts.cancelLabel || t.modalCancel || 'Cancel';
		cancelBtn.addEventListener( 'click', () => { overlay.remove(); resolve( false ); } );
		const okBtn = document.createElement( 'button' );
		okBtn.className = 'jt-btn ' + ( opts.danger ? 'jt-btn-danger' : 'jt-btn-fill' );
		okBtn.textContent = opts.confirmLabel || t.modalConfirm || 'Confirm';
		okBtn.addEventListener( 'click', () => { overlay.remove(); resolve( true ); } );
		actions.appendChild( cancelBtn );
		actions.appendChild( okBtn );
		box.appendChild( actions );
		overlay.appendChild( box );
		overlay.addEventListener( 'click', ( e ) => { if ( e.target === overlay ) { overlay.remove(); resolve( false ); } } );
		document.body.appendChild( overlay );
		( opts.danger ? cancelBtn : okBtn ).focus();
	} );
}

/**
 * Report dialog: a reason (the moderation queue's own list) plus optional
 * details. A report needs a reason; free text alone used to be filed as
 * "Other", empty included. The dialog hands { reason, description } to
 * `submit` and closes only when it resolves true, so a failed request keeps
 * the chosen reason and typed details for another try.
 *
 * @param {string}   message Dialog question.
 * @param {Object}   labels  The store's i18n (state.i18n): reasons and button text.
 * @param {Function} submit  ( { reason, description } ) => Promise<boolean>.
 * @return {Promise<true|null>} true once submitted, null when cancelled.
 */
function jetonomyReport( message, labels, submit ) {
	return new Promise( ( resolve ) => {
		const t       = jtModalI18n();
		const i18n    = labels || {};
		const reasons = i18n.reportReasons || { spam: 'Spam', offensive: 'Offensive', off_topic: 'Off-topic', harassment: 'Harassment', other: 'Other' };
		const overlay = document.createElement( 'div' );
		overlay.className = 'jt-modal-overlay';
		const box = document.createElement( 'div' );
		box.className = 'jt-modal-box';
		box.setAttribute( 'role', 'dialog' );
		box.setAttribute( 'aria-modal', 'true' );
		const msg = document.createElement( 'p' );
		msg.className = 'jt-modal-msg';
		msg.id = 'jt-report-title';
		msg.textContent = message;
		box.setAttribute( 'aria-labelledby', msg.id );
		box.appendChild( msg );

		const list = document.createElement( 'div' );
		list.className = 'jt-report-reasons';
		list.setAttribute( 'role', 'radiogroup' );
		list.setAttribute( 'aria-labelledby', msg.id );
		Object.keys( reasons ).forEach( ( key ) => {
			const label = document.createElement( 'label' );
			label.className = 'jt-report-reason';
			const radio = document.createElement( 'input' );
			radio.type = 'radio';
			radio.name = 'jt-report-reason';
			radio.value = key;
			label.appendChild( radio );
			label.appendChild( document.createTextNode( ' ' + reasons[ key ] ) );
			list.appendChild( label );
		} );
		box.appendChild( list );

		const details = document.createElement( 'textarea' );
		details.className = 'jt-modal-input jt-input';
		details.rows = 3;
		details.placeholder = i18n.reportDetails || 'Add details (optional, up to 2,000 characters)';
		// The server refuses longer notes; the limit is in the placeholder too.
		details.maxLength = parseInt( i18n.reportDetailsMax, 10 ) || 2000;
		details.setAttribute( 'aria-label', details.placeholder );
		box.appendChild( details );

		const hint = document.createElement( 'p' );
		hint.className = 'jt-modal-hint';
		hint.setAttribute( 'aria-live', 'polite' );
		box.appendChild( hint );

		const actions = document.createElement( 'div' );
		actions.className = 'jt-modal-actions';
		const cancelBtn = document.createElement( 'button' );
		cancelBtn.type = 'button';
		cancelBtn.className = 'jt-btn jt-btn-ghost';
		cancelBtn.textContent = t.modalCancel || 'Cancel';
		const okBtn = document.createElement( 'button' );
		okBtn.type = 'button';
		okBtn.className = 'jt-btn jt-btn-fill';
		okBtn.textContent = i18n.reportSubmit || 'Report';
		let release = () => {};
		const close = ( value ) => { release(); overlay.remove(); resolve( value ); };
		cancelBtn.addEventListener( 'click', () => close( null ) );
		okBtn.addEventListener( 'click', () => {
			const picked = list.querySelector( 'input:checked' );
			if ( ! picked ) {
				hint.textContent = i18n.reportChooseReason || 'Choose a reason.';
				const first = list.querySelector( 'input' );
				if ( first ) first.focus();
				return;
			}
			okBtn.disabled = true;
			submit( { reason: picked.value, description: details.value.trim() } ).catch( () => false ).then( ( sent ) => {
				if ( sent ) {
					close( true );
				} else {
					// A disabled button cannot keep focus, so without this focus fell to <body>, outside the dialog.
					okBtn.disabled = false;
					okBtn.focus();
				}
			} );
		} );
		list.addEventListener( 'change', () => { hint.textContent = ''; } );
		actions.appendChild( cancelBtn );
		actions.appendChild( okBtn );
		box.appendChild( actions );
		overlay.appendChild( box );
		overlay.addEventListener( 'click', ( e ) => { if ( e.target === overlay ) close( null ); } );
		document.body.appendChild( overlay );
		if ( 'function' === typeof window.jetonomyTrapDialog ) release = window.jetonomyTrapDialog( overlay, () => close( null ) );
		const first = list.querySelector( 'input' );
		if ( first ) first.focus();
	} );
}

/**
 * File a report through POST /flags and toast the outcome.
 *
 * @param {string} objectType post | reply | user.
 * @param {string} objectId   Reported object id.
 * @param {Object} report     { reason, description } from jetonomyReport().
 * @param {Object} i18n       The store's i18n (state.i18n).
 * @return {Promise<boolean>} Whether the report was filed.
 */
async function jtSubmitFlag( objectType, objectId, report, i18n ) {
	const t   = i18n || {};
	const res = await window.jetonomyRest.restFetch( '/flags', {
		method: 'POST',
		body: { object_type: objectType, object_id: parseInt( objectId, 10 ), reason: report.reason, description: report.description },
	} );
	// Reporting something you already reported is a finished state, not a failure: say so in the toast and let the
	// dialog close (and the trigger show "reported"), instead of leaving the form open to be filled in again.
	const already = ! res.ok && ( 409 === res.status || ( res.data && 'jetonomy_already_flagged' === res.data.code ) );
	if ( window.bnToast ) {
		if ( res.ok ) {
			window.bnToast( t.reportedThankYou || 'Reported. Thank you.' );
		} else if ( already ) {
			window.bnToast( ( res.data && res.data.message ) || t.alreadyReported || 'You already reported this.' );
		} else if ( 0 === res.status ) {
			window.bnToast( t.networkError || 'Network error. Please try again.', 'error' );
		} else {
			window.bnToast( ( res.data && res.data.message ) || t.failedReport || 'Failed to submit report.', 'error' );
		}
	}
	return res.ok || already;
}

function jetonomyPrompt( message, options ) {
	// Back-compat: every caller before 1.9.4 passed a plain placeholder string.
	const opts = 'string' === typeof options ? { placeholder: options } : ( options || {} );
	// Type-to-confirm (requireMatch) lives only in the shared window.jetonomyPrompt
	// (jetonomy-modals.js), which the space purge calls; this copy serves the
	// free-text prompts (report reasons, split title).

	return new Promise( ( resolve ) => {
		const t = jtModalI18n();
		const overlay = document.createElement( 'div' );
		overlay.className = 'jt-modal-overlay';
		const box = document.createElement( 'div' );
		box.className = 'jt-modal-box';
		const msg = document.createElement( 'p' );
		msg.className = 'jt-modal-msg';
		msg.textContent = message;
		box.appendChild( msg );
		const input = document.createElement( 'textarea' );
		input.className = 'jt-modal-input jt-input';
		input.placeholder = opts.placeholder || '';
		input.rows = 3;
		box.appendChild( input );
		const actions = document.createElement( 'div' );
		actions.className = 'jt-modal-actions';
		const cancelBtn = document.createElement( 'button' );
		cancelBtn.className = 'jt-btn jt-btn-ghost';
		cancelBtn.textContent = t.modalCancel || 'Cancel';
		cancelBtn.addEventListener( 'click', () => { overlay.remove(); resolve( null ); } );
		const okBtn = document.createElement( 'button' );
		okBtn.className = 'jt-btn jt-btn-fill' + ( opts.danger ? ' jt-btn-danger' : '' );
		okBtn.textContent = opts.confirmLabel || t.modalSubmit || 'Submit';
		okBtn.addEventListener( 'click', () => { overlay.remove(); resolve( input.value.trim() ); } );
		actions.appendChild( cancelBtn );
		actions.appendChild( okBtn );
		box.appendChild( actions );
		overlay.appendChild( box );
		overlay.addEventListener( 'click', ( e ) => { if ( e.target === overlay ) { overlay.remove(); resolve( null ); } } );
		document.body.appendChild( overlay );
		input.focus();
	} );
}


/**
 * Space picker modal — shows a dropdown of available spaces, excluding the current one.
 * Fetches from GET /jetonomy/v1/spaces. Resolves with the selected space ID (string) or null.
 *
 * @param {string} title          Modal heading text.
 * @param {string|number} excludeSpaceId  The space to exclude from the list.
 * @return {Promise<string|null>}
 */
function jetonomySpacePicker( title, excludeSpaceId ) {
	return new Promise( ( resolve ) => {
		const t = jtModalI18n();
		const overlay = document.createElement( 'div' );
		overlay.className = 'jt-modal-overlay';
		const box = document.createElement( 'div' );
		box.className = 'jt-modal-box';
		const msg = document.createElement( 'p' );
		msg.className = 'jt-modal-msg';
		msg.textContent = title;
		box.appendChild( msg );
		const select = document.createElement( 'select' );
		select.className = 'jt-modal-input jt-input';
		const loadingOpt = document.createElement( 'option' );
		loadingOpt.textContent = t.loadingSpaces || 'Loading spaces…';
		loadingOpt.disabled = true;
		loadingOpt.selected = true;
		select.appendChild( loadingOpt );
		box.appendChild( select );
		const actions = document.createElement( 'div' );
		actions.className = 'jt-modal-actions';
		const cancelBtn = document.createElement( 'button' );
		cancelBtn.className = 'jt-btn jt-btn-ghost';
		cancelBtn.textContent = t.modalCancel || 'Cancel';
		cancelBtn.addEventListener( 'click', () => { overlay.remove(); resolve( null ); } );
		const okBtn = document.createElement( 'button' );
		okBtn.className = 'jt-btn jt-btn-fill';
		okBtn.textContent = t.modalMove || 'Move';
		okBtn.disabled = true;
		okBtn.addEventListener( 'click', () => { overlay.remove(); resolve( select.value || null ); } );
		actions.appendChild( cancelBtn );
		actions.appendChild( okBtn );
		box.appendChild( actions );
		overlay.appendChild( box );
		overlay.addEventListener( 'click', ( e ) => { if ( e.target === overlay ) { overlay.remove(); resolve( null ); } } );
		document.body.appendChild( overlay );

		// Fetch EVERY space the viewer can move into, not the first page.
		// This asked for /spaces with no params, so it got the default 20 and
		// silently dropped the rest - on a bbPress import, where each forum
		// becomes a space, most targets were simply absent from the dialog
		//
		// The endpoint caps `limit` at 100, so pages are followed until the
		// reported total is reached. No search box: a native <select> already
		// does type-ahead, so adding one would reimplement the browser.
		const fetchAllSpaces = ( acc = [], offset = 0 ) =>
			window.jetonomyRest.restFetch( '/spaces?movable_by_me=1&limit=100&offset=' + offset )
				// restFetch resolves on errors too; reject so the .catch below
				// says the list failed instead of "No other spaces available".
				.then( ( r ) => {
					if ( ! r || ! r.ok ) {
						throw new Error( 'spaces' );
					}
					return r.data || {};
				} )
				.then( ( data ) => {
					const page = Array.isArray( data.data ) ? data.data : ( Array.isArray( data ) ? data : [] );
					const all = acc.concat( page );
					const total = data.meta && data.meta.total ? Number( data.meta.total ) : all.length;
					// Stop on a short page too, so a bad total can never loop forever.
					if ( page.length > 0 && all.length < total ) {
						return fetchAllSpaces( all, offset + page.length );
					}
					return all;
				} );

		fetchAllSpaces()
			.then( ( spaces ) => {
				spaces.forEach( ( s ) => {
					if ( String( s.id ) === String( excludeSpaceId ) ) return;
					const opt = document.createElement( 'option' );
					opt.value = s.id;
					opt.textContent = s.title;
					select.appendChild( opt );
				} );
				// The placeholder stayed on "Loading…" after the list arrived and
				// read as stuck; it now says what to do.
				if ( select.options.length <= 1 ) {
					loadingOpt.textContent = t.noOtherSpaces || 'No other spaces available';
				} else {
					loadingOpt.textContent = t.chooseSpaceOption || 'Select space…';
					select.addEventListener( 'change', () => { okBtn.disabled = ! select.value; } );
				}
			} )
			.catch( () => {
				while ( select.firstChild ) select.removeChild( select.firstChild );
				const failOpt = document.createElement( 'option' );
				failOpt.textContent = t.failedLoadSpaces || 'Failed to load spaces';
				failOpt.disabled = true;
				select.appendChild( failOpt );
			} );
	} );
}

/**
 * Post picker modal for merge — search and select a target topic.
 *
 * Backwards-compatible signature: existing callers passing only
 * (title, excludePostId, spaceId) still work. New optional 4th arg
 * `sourceTitle` shows a "From: …" banner so the moderator never has to
 * mentally hold the source-topic title while reading candidates.
 *
 * All inline styles are gone — every node carries a `.jt-modal-picker-*`
 * class instead, so themes and dark mode can override via the standard
 * token cascade without fighting `style=""` specificity.
 */
function jetonomyPostPicker( title, excludePostId, spaceId, sourceTitle ) {
	return new Promise( ( resolve ) => {
		const t = jtModalI18n();
		const overlay = document.createElement( 'div' );
		overlay.className = 'jt-modal-overlay';
		const box = document.createElement( 'div' );
		box.className = 'jt-modal-box jt-modal-picker';

		const header = document.createElement( 'div' );
		header.className = 'jt-modal-picker-header';
		const heading = document.createElement( 'h2' );
		heading.className = 'jt-modal-picker-title';
		heading.textContent = title;
		header.appendChild( heading );
		if ( sourceTitle && '' !== String( sourceTitle ).trim() ) {
			const sourceLine = document.createElement( 'p' );
			sourceLine.className = 'jt-modal-picker-source';
			const fromLabel = document.createElement( 'span' );
			fromLabel.className = 'jt-modal-picker-source-label';
			fromLabel.textContent = t.mergeFromLabel || 'From';
			const sourceName = document.createElement( 'span' );
			sourceName.className = 'jt-modal-picker-source-name';
			sourceName.textContent = sourceTitle;
			sourceLine.append( fromLabel, sourceName );
			header.appendChild( sourceLine );
		}
		box.appendChild( header );

		const searchWrap = document.createElement( 'div' );
		searchWrap.className = 'jt-modal-picker-search';
		const searchInput = document.createElement( 'input' );
		searchInput.type = 'search';
		searchInput.className = 'jt-modal-picker-input';
		searchInput.placeholder = t.searchTopicPlaceholder || 'Search topics...';
		searchInput.setAttribute( 'aria-label', t.searchTopicPlaceholder || 'Search topics' );
		searchWrap.appendChild( searchInput );
		box.appendChild( searchWrap );

		const resultsList = document.createElement( 'div' );
		resultsList.className = 'jt-modal-picker-results';
		resultsList.setAttribute( 'role', 'listbox' );
		box.appendChild( resultsList );

		// Hint shown until the visitor has typed enough to fire a search.
		const hint = document.createElement( 'p' );
		hint.className = 'jt-modal-picker-hint';
		hint.textContent = t.pickerHintTwoChars || 'Type at least 2 characters to search.';
		resultsList.appendChild( hint );

		let selectedId   = null;
		let selectedItem = null;
		let items        = [];

		const setSelection = ( item, id ) => {
			if ( selectedItem ) {
				selectedItem.classList.remove( 'is-selected' );
				selectedItem.setAttribute( 'aria-selected', 'false' );
			}
			selectedItem = item;
			selectedId   = id;
			if ( item ) {
				item.classList.add( 'is-selected' );
				item.setAttribute( 'aria-selected', 'true' );
				okBtn.disabled = false;
			} else {
				okBtn.disabled = true;
			}
		};

		const actionsDiv = document.createElement( 'div' );
		actionsDiv.className = 'jt-modal-actions';
		const cancelBtn = document.createElement( 'button' );
		cancelBtn.className = 'jt-btn jt-btn-ghost';
		cancelBtn.type = 'button';
		cancelBtn.textContent = t.modalCancel || 'Cancel';
		cancelBtn.addEventListener( 'click', () => { overlay.remove(); resolve( null ); } );
		const okBtn = document.createElement( 'button' );
		okBtn.className = 'jt-btn jt-btn-fill';
		okBtn.type = 'button';
		okBtn.textContent = t.modalMerge || 'Merge';
		okBtn.disabled = true;
		okBtn.addEventListener( 'click', () => { overlay.remove(); resolve( selectedId ); } );
		actionsDiv.append( cancelBtn, okBtn );
		box.appendChild( actionsDiv );
		overlay.appendChild( box );

		overlay.addEventListener( 'click', ( e ) => {
			if ( e.target === overlay ) { overlay.remove(); resolve( null ); }
		} );

		// Esc closes, arrow keys + enter drive the list (so power users
		// never need to round-trip through the mouse).
		const onKey = ( e ) => {
			if ( e.key === 'Escape' ) {
				e.preventDefault();
				overlay.remove();
				document.removeEventListener( 'keydown', onKey );
				resolve( null );
				return;
			}
			if ( ! items.length ) return;
			const idx = selectedItem ? items.indexOf( selectedItem ) : -1;
			if ( e.key === 'ArrowDown' ) {
				e.preventDefault();
				const next = items[ Math.min( items.length - 1, idx + 1 ) ];
				if ( next ) {
					setSelection( next, next.dataset.pickerId );
					next.scrollIntoView( { block: 'nearest' } );
				}
			} else if ( e.key === 'ArrowUp' ) {
				e.preventDefault();
				const prev = items[ Math.max( 0, idx - 1 ) ];
				if ( prev ) {
					setSelection( prev, prev.dataset.pickerId );
					prev.scrollIntoView( { block: 'nearest' } );
				}
			} else if ( e.key === 'Enter' && document.activeElement !== okBtn && document.activeElement !== cancelBtn ) {
				if ( selectedId ) {
					e.preventDefault();
					overlay.remove();
					document.removeEventListener( 'keydown', onKey );
					resolve( selectedId );
				}
			}
		};
		document.addEventListener( 'keydown', onKey );

		document.body.appendChild( overlay );
		searchInput.focus();


		const renderEmpty = ( message, isError ) => {
			while ( resultsList.firstChild ) resultsList.removeChild( resultsList.firstChild );
			const empty = document.createElement( 'p' );
			empty.className = isError ? 'jt-modal-picker-hint is-error' : 'jt-modal-picker-hint';
			empty.textContent = message;
			resultsList.appendChild( empty );
			items = [];
			setSelection( null, null );
		};

		const renderItem = ( p ) => {
			const item = document.createElement( 'button' );
			item.type = 'button';
			item.className = 'jt-modal-picker-item';
			item.setAttribute( 'role', 'option' );
			item.setAttribute( 'aria-selected', 'false' );
			item.dataset.pickerId = String( p.id );

			const titleEl = document.createElement( 'span' );
			titleEl.className = 'jt-modal-picker-item-title';
			titleEl.textContent = p.title || '(untitled)';
			item.appendChild( titleEl );

			const metaEl = document.createElement( 'span' );
			metaEl.className = 'jt-modal-picker-item-meta';

			if ( p.space_title ) {
				const spaceChip = document.createElement( 'span' );
				spaceChip.className = 'jt-modal-picker-space-chip';
				spaceChip.textContent = p.space_title;
				metaEl.appendChild( spaceChip );
			}

			const replyCount = parseInt( p.reply_count, 10 );
			if ( Number.isFinite( replyCount ) && replyCount > 0 ) {
				const replyStat = document.createElement( 'span' );
				replyStat.className = 'jt-modal-picker-item-stat';
				const replyLabel = 1 === replyCount
					? ( t.pickerReplySingular || '%d reply' )
					: ( t.pickerReplyPlural || '%d replies' );
				replyStat.textContent = replyLabel.replace( '%d', String( replyCount ) );
				metaEl.appendChild( replyStat );
			}

			item.appendChild( metaEl );

			item.addEventListener( 'click', () => setSelection( item, item.dataset.pickerId ) );
			item.addEventListener( 'dblclick', () => {
				setSelection( item, item.dataset.pickerId );
				overlay.remove();
				document.removeEventListener( 'keydown', onKey );
				resolve( item.dataset.pickerId );
			} );
			return item;
		};

		let debounce = null;
		searchInput.addEventListener( 'input', () => {
			clearTimeout( debounce );
			debounce = setTimeout( () => {
				const q = searchInput.value.trim();
				if ( q.length < 2 ) {
					renderEmpty( t.pickerHintTwoChars || 'Type at least 2 characters to search.', false );
					return;
				}
				resultsList.classList.add( 'is-loading' );
				window.jetonomyRest.restFetch( `/search?q=${ encodeURIComponent( q ) }&type=post` )
					.then( r => r.data || {} )
					.then( data => {
						resultsList.classList.remove( 'is-loading' );
						const posts = ( data.data || data.results || data || [] ).filter( p => String( p.id ) !== String( excludePostId ) );
						if ( ! Array.isArray( posts ) || posts.length === 0 ) {
							renderEmpty( t.noTopicsFound || 'No topics found', false );
							return;
						}
						while ( resultsList.firstChild ) resultsList.removeChild( resultsList.firstChild );
						items = [];
						posts.forEach( p => {
							const item = renderItem( p );
							resultsList.appendChild( item );
							items.push( item );
						} );
						// Auto-select first item so Enter is a one-keystroke confirm.
						setSelection( items[ 0 ], items[ 0 ].dataset.pickerId );
					} )
					.catch( () => {
						resultsList.classList.remove( 'is-loading' );
						renderEmpty( t.searchFailed || 'Search failed', true );
					} );
			}, 300 );
		} );
	} );
}

/**
 * Resolve the trigger element for an action handler.
 *
 * When the Interactivity API runtime fires the action (the normal path)
 * `getElement().ref` is the bound click target. When the action is invoked
 * from the pagination-hydrator fallback (Load More appended reply cards
 * that the runtime never hydrated) `getElement()` returns nothing, so we
 * fall back to the `currentTarget` the hydrator sets on the synthetic event.
 *
 * Every reply-card action passes through here so the same code path serves
 * both the hydrated and the appended cards.
 */
function triggerOf( event ) {
    try {
        const el = getElement();
        if ( el && el.ref ) return el.ref;
    } catch ( e ) {
        // getElement() throws outside an IA render scope. Fall through to
        // the event-based fallback.
    }
    return ( event && event.currentTarget ) || null;
}


// ── Avatar square-crop helpers (1.5.0) ─────────────────────────────────────
// Plain module-scope state: the crop dialog is a single instance per page.
const avatarCrop = { file: null, input: null, url: '', scale: 1, x: 0, y: 0, bound: false };

function avatarCropLayout() {
    const viewport = document.getElementById( 'jt-crop-viewport' );
    const img      = document.getElementById( 'jt-crop-image' );
    if ( ! viewport || ! img || ! img.naturalWidth ) return;

    const vp   = viewport.clientWidth;
    // Cover the square viewport at scale 1, scale up from there.
    const base = ( vp / Math.min( img.naturalWidth, img.naturalHeight ) ) * avatarCrop.scale;
    const w    = img.naturalWidth * base;
    const h    = img.naturalHeight * base;

    // Clamp the pan so the image always covers the viewport.
    const maxX = Math.max( 0, ( w - vp ) / 2 );
    const maxY = Math.max( 0, ( h - vp ) / 2 );
    avatarCrop.x = Math.min( maxX, Math.max( -maxX, avatarCrop.x ) );
    avatarCrop.y = Math.min( maxY, Math.max( -maxY, avatarCrop.y ) );

    img.style.width     = w + 'px';
    img.style.height    = h + 'px';
    img.style.transform = 'translate(calc(-50% + ' + avatarCrop.x + 'px), calc(-50% + ' + avatarCrop.y + 'px))';
}

function avatarCropBindDrag() {
    if ( avatarCrop.bound ) return;
    avatarCrop.bound = true;

    // Native Esc fires 'close' without going through our cancel action -
    // release the object URL and reset the file input there too.
    document.getElementById( 'jt-avatar-crop' )?.addEventListener( 'close', () => {
        if ( avatarCrop.url ) URL.revokeObjectURL( avatarCrop.url );
        if ( avatarCrop.input ) avatarCrop.input.value = '';
        avatarCrop.url = '';
    } );

    const viewport = document.getElementById( 'jt-crop-viewport' );
    if ( ! viewport ) return;
    let dragging = false;
    let startX = 0;
    let startY = 0;
    let originX = 0;
    let originY = 0;
    viewport.addEventListener( 'pointerdown', ( e ) => {
        dragging = true;
        startX   = e.clientX;
        startY   = e.clientY;
        originX  = avatarCrop.x;
        originY  = avatarCrop.y;
        viewport.setPointerCapture( e.pointerId );
        e.preventDefault();
    } );
    viewport.addEventListener( 'pointermove', ( e ) => {
        if ( ! dragging ) return;
        avatarCrop.x = originX + ( e.clientX - startX );
        avatarCrop.y = originY + ( e.clientY - startY );
        avatarCropLayout();
    } );
    const end = () => { dragging = false; };
    viewport.addEventListener( 'pointerup', end );
    viewport.addEventListener( 'pointercancel', end );
}

function avatarCropRender() {
    return new Promise( ( resolve ) => {
        const viewport = document.getElementById( 'jt-crop-viewport' );
        const img      = document.getElementById( 'jt-crop-image' );
        if ( ! viewport || ! img || ! img.naturalWidth ) {
            resolve( null );
            return;
        }
        const vp    = viewport.clientWidth;
        const base  = ( vp / Math.min( img.naturalWidth, img.naturalHeight ) ) * avatarCrop.scale;
        const size  = 512;
        // Viewport center maps to image center + pan offset (in display px).
        const srcW  = vp / base;
        const srcX  = ( img.naturalWidth / 2 ) - ( avatarCrop.x / base ) - ( srcW / 2 );
        const srcY  = ( img.naturalHeight / 2 ) - ( avatarCrop.y / base ) - ( srcW / 2 );

        const canvas  = document.createElement( 'canvas' );
        canvas.width  = size;
        canvas.height = size;
        const ctx2d   = canvas.getContext( '2d' );
        ctx2d.imageSmoothingQuality = 'high';
        ctx2d.drawImage( img, srcX, srcY, srcW, srcW, 0, 0, size, size );

        const isPng = avatarCrop.file && 'image/png' === avatarCrop.file.type;
        canvas.toBlob( resolve, isPng ? 'image/png' : 'image/jpeg', 0.9 );
    } );
}

function avatarCropClose() {
    const dialog = document.getElementById( 'jt-avatar-crop' );
    if ( dialog && dialog.open ) dialog.close();
    if ( avatarCrop.url ) URL.revokeObjectURL( avatarCrop.url );
    if ( avatarCrop.input ) avatarCrop.input.value = '';
    avatarCrop.file  = null;
    avatarCrop.input = null;
    avatarCrop.url   = '';
}

// Upload a (possibly cropped) avatar file via the shared media pipeline and
// stage the URL in the form. Generator so store actions can yield* into it.
function* avatarUpload( file, input ) {
    if ( ! window.jetonomyRest || typeof window.jetonomyRest.restFetch !== 'function' ) {
        if ( window.bnToast ) window.bnToast( state.i18n?.failedSaveProfile || 'Failed to save profile.', 'error' );
        return;
    }
    const fd = new FormData();
    fd.append( 'file', file );

    const result = yield window.jetonomyRest.restFetch( '/media', { method: 'POST', body: fd } );
    input.value  = '';

    if ( ! result.ok || ! result.data || ! result.data.url ) {
        const msg = ( result.data && result.data.message ) || state.i18n?.failedSaveProfile || 'Failed to save profile.';
        if ( window.bnToast ) window.bnToast( msg, 'error' );
        return;
    }

    const form   = input.closest( 'form' );
    const hidden = form?.querySelector( '[name="avatar_url"]' );
    if ( hidden ) hidden.value = result.data.url;

    const preview = document.getElementById( 'jt-avatar-preview' );
    if ( preview ) preview.src = result.data.url;
    document.getElementById( 'jt-avatar-remove' )?.removeAttribute( 'hidden' );
}

// Elements a quote keeps. Anything else is unwrapped to its text, and the
// QUOTE_SKIP set (earlier quotes, media, embeds, controls) is dropped whole.
const QUOTE_KEEP = new Set( [ 'P', 'UL', 'OL', 'LI', 'PRE', 'CODE', 'STRONG', 'EM', 'B', 'I', 'A', 'BR' ] );
const QUOTE_SKIP = new Set( [ 'BLOCKQUOTE', 'IMG', 'PICTURE', 'FIGURE', 'IFRAME', 'VIDEO', 'AUDIO', 'SVG', 'CANVAS', 'OBJECT', 'EMBED', 'SCRIPT', 'STYLE', 'TEMPLATE', 'NOSCRIPT', 'BUTTON', 'INPUT', 'SELECT', 'TEXTAREA', 'FORM' ] );

/**
 * Copy a rendered reply body into a quote, keeping its structure.
 *
 * Rebuilds each kept element fresh (no attributes except an http(s) link
 * target) and copies text as text nodes, so no markup from the page is
 * carried over as HTML. The saved reply is still kses-filtered server side.
 *
 * @param {Node}   from Source node (the .jt-reply-body).
 * @param {Node}   to   Destination node.
 * @param {Object} budget `{ left: n }` characters of text still allowed.
 */
function quoteCopy( from, to, budget ) {
    for ( const node of from.childNodes ) {
        if ( budget.left <= 0 ) {
            return;
        }
        if ( Node.TEXT_NODE === node.nodeType ) {
            const text = node.nodeValue;
            to.appendChild( document.createTextNode( text.length > budget.left ? text.slice( 0, budget.left ).trimEnd() + '…' : text ) );
            budget.left -= text.trim() ? text.length : 0;
            continue;
        }
        if ( Node.ELEMENT_NODE !== node.nodeType ) {
            continue;
        }
        const tag = node.tagName.toUpperCase();
        if ( QUOTE_SKIP.has( tag ) ) {
            continue;
        }
        let into = to;
        if ( QUOTE_KEEP.has( tag ) ) {
            into = document.createElement( tag.toLowerCase() );
            if ( 'A' === tag && /^https?:/i.test( node.href ) ) {
                into.href = node.href;
            }
            to.appendChild( into );
        }
        quoteCopy( node, into, budget );
    }
}

/**
 * Append a freshly-posted TOP-LEVEL reply in place instead of full-reloading
 * the thread. Re-fetches the current thread (HTML, not JSON — same approach as
 * the Load More handler), lifts out the server-rendered card for the new reply,
 * appends it to #jt-replies-container, and hydrates it so its action buttons
 * (vote/reply/quote/more) work immediately. Returns true on success; on any
 * miss (paginated thread where the reply isn't on this page, markup change,
 * network error) returns false so the caller can fall back to a reload.
 *
 * @param {number|string} newId Reply id from the create response.
 * @return {Promise<boolean>}
 */
async function appendNewReply( newId ) {
    try {
        const container = document.getElementById( 'jt-replies-container' );
        if ( ! container || ! newId ) return false;
        if ( container.querySelector( '[data-reply-id="' + newId + '"]' ) ) return true; // already there
        const res = await fetch( window.location.href, { credentials: 'same-origin' } );
        if ( ! res.ok ) return false;
        const doc = new DOMParser().parseFromString( await res.text(), 'text/html' );
        const fresh = doc.getElementById( 'jt-replies-container' );
        const marker = fresh?.querySelector( '[data-reply-id="' + newId + '"]' );
        if ( ! marker ) return false;
        // Climb to the top-level wrapper (direct child of the container).
        let node = marker;
        while ( node && node.parentElement !== fresh ) node = node.parentElement;
        if ( ! node ) return false;
        const adopted = document.importNode( node, true );
        container.appendChild( adopted );
        if ( typeof window.jetonomyHydrateInteractive === 'function' ) {
            window.jetonomyHydrateInteractive( [ adopted ] );
        }
        // Bump any reply-count pills so the header stays in sync.
        document.querySelectorAll( '.jt-replies-section .jt-count-pill' ).forEach( ( pill ) => {
            const n = parseInt( pill.textContent, 10 );
            if ( ! isNaN( n ) ) pill.textContent = String( n + 1 );
        } );
        adopted.scrollIntoView( { behavior: 'smooth', block: 'center' } );
        return true;
    } catch ( e ) {
        return false;
    }
}

// Ban, silence and lift all end here: a failure says why and keeps the page;
// a success reloads (the server re-renders badge + controls) and confirms it.
function moderationDone( btn, res, okMsg, failMsg ) {
    if ( ! res.ok ) {
        btn.disabled = false;
        const msg = ( res.data && res.data.message ) || failMsg || 'Something went wrong. Please try again.';
        if ( window.bnToast ) {
            window.bnToast( msg, 'error' );
        }
        return;
    }
    try {
        window.sessionStorage.setItem( 'jetonomyToast', okMsg );
    } catch ( e ) {
        // Storage blocked: the reload still shows the new state, just without the toast.
    }
    window.location.reload();
}

/**
 * URL of the page a new top-level reply lands on, anchored to it.
 *
 * Under the default oldest-first order a new reply is the last one, so it sits
 * on the last page; on a long thread that is not the page being read. Returns
 * '' for other orders (newest-first puts it on page 1, best is unknown).
 *
 * @param {number|string} newId Reply id from the create response.
 * @return {string}
 */
function lastReplyPageUrl( newId ) {
    const list    = document.getElementById( 'jt-replies-container' );
    const perPage = parseInt( list?.dataset.perPage, 10 );
    const count   = parseInt( list?.dataset.topLevel, 10 );
    if ( ! newId || ! perPage || isNaN( count ) || 'oldest' !== list.dataset.sort ) {
        return '';
    }
    const url  = new URL( window.location.href );
    const page = Math.ceil( ( count + 1 ) / perPage );
    if ( page > 1 ) {
        url.searchParams.set( 'rpg', String( page ) );
    } else {
        url.searchParams.delete( 'rpg' );
    }
    url.hash = 'reply-' + newId;
    return url.toString();
}

/** Mark a notifications-page row read in place (ported from notifications-page.js). */
function notifMarkRowRead( row ) {
    row.classList.remove( 'unread' );
    row.setAttribute( 'data-jt-notif-read', '1' );
    const dot = row.querySelector( '.jt-notif-dot' );
    if ( dot ) dot.remove();
    const markBtn = row.querySelector( '[data-jt-notif-action="mark_read"]' );
    if ( markBtn ) {
        const li = markBtn.closest( 'li' );
        if ( li ) li.remove();
    }
}

/**
 * Lower every unread-count badge on the page (header bell, user panel, Unread tab)
 * by `by`, or clear them when `by` is null. The server renders them; reads made
 * here must not leave them showing the old number until a reload.
 */
function notifLowerUnreadBadges( by ) {
    // header.js owns the badge list; it is enqueued with the header that renders them.
    window.jtLowerUnreadBadges?.( by );
}

/**
 * Show the server's filter-tab counts (counts_by_filter, returned by the
 * delete and bulk routes) on the notifications page tabs after rows go away
 * or are read. Unread goes through header.js so the bell and panel agree.
 *
 * @param {Object|undefined} counts { all, unread, mentions, replies, votes, badges }.
 */
function notifSetTabCounts( counts ) {
    if ( ! counts || ! window.jtSetCountBadge ) return;
    document.querySelectorAll( '[data-jt-notif-tab]' ).forEach( ( tab ) => {
        const slug = tab.getAttribute( 'data-jt-notif-tab' );
        if ( 'unread' !== slug && 'number' === typeof counts[ slug ] ) {
            window.jtSetCountBadge( tab, 'jt-notif-tab__count', counts[ slug ] );
        }
    } );
    window.jtSetUnreadBadges?.( counts.unread );
}

/**
 * Re-render the notifications page from the server (same URL, so the filter and
 * page stay) when the unread count changed under it. header.js calls it from
 * its refocus refresh; the router swaps the region and re-hydrates it.
 */
window.jtReloadNotifList = async function () {
    if ( ! document.querySelector( '[data-jt-notif-list], .jt-notif-tabs' ) ) return;
    // Rows carry data-wp-key, so the router keeps each row's node (and its
    // tick) by notification id; a new row on top gets a node of its own.
    await reloadRegion();
    notifUpdateBulkbar();
};

/** Refresh the notifications bulk toolbar count + visibility from current checks. */
function notifUpdateBulkbar() {
    const bulkbar = document.querySelector( '[data-jt-notif-bulkbar]' );
    const list = document.querySelector( '[data-jt-notif-list]' );
    if ( ! bulkbar || ! list ) return;
    const checked = list.querySelectorAll( '.jt-notif-cb:checked' );
    const countEl = bulkbar.querySelector( '[data-jt-notif-selected-count]' );
    if ( countEl ) countEl.textContent = String( checked.length );
    if ( checked.length > 0 ) bulkbar.removeAttribute( 'hidden' );
    else bulkbar.setAttribute( 'hidden', '' );
}

/** Set the cover-image preview within a form. Shared by the new-space +
 * edit-space cover uploaders (data-jt-cover-* markup is identical on both). */
// The schedule picked in templates/partials/schedule-fields.php, as the
// site-timezone wall-clock value the server expects ('' when date or time is
// missing). Not stamped with the browser's zone: the time means "this time in
// the site's timezone", wherever the author is - the core post scheduler's rule.
function jtScheduleValue( form ) {
    const dateVal   = form.querySelector( '[name="published_date"]' )?.value?.trim() || '';
    const hourVal   = form.querySelector( '[name="published_hour"]' )?.value?.trim() || '';
    const minuteVal = form.querySelector( '[name="published_minute"]' )?.value?.trim() || '';
    return dateVal && hourVal && minuteVal ? `${ dateVal }T${ hourVal }:${ minuteVal }:00` : '';
}

// Approve/deny a pending join request from the space-members mod panel.
// Returns a promise so the Interactivity action can `yield` it. On success
// the row is removed; when the last row goes, the whole panel is removed.
function jtModerateJoinRequest( btn, action ) {
    const spaceId   = btn && btn.getAttribute( 'data-space-id' );
    const requestId = btn && btn.getAttribute( 'data-request-id' );
    if ( ! spaceId || ! requestId ) return Promise.resolve();
    const row = btn.closest( '[data-jt-pending-row]' );
    if ( row ) row.querySelectorAll( 'button' ).forEach( ( b ) => { b.disabled = true; } );
    return window.jetonomyRest.restFetch(
        '/spaces/' + parseInt( spaceId, 10 ) + '/join-requests/' + parseInt( requestId, 10 ) + '/' + action,
        { method: 'POST', body: {} }
    ).then( ( res ) => {
        if ( res && res.ok && res.data && res.data.message && window.bnToast ) {
            window.bnToast( res.data.message );
        }
        if ( ! res || ! res.ok ) {
            const msg = ( res && res.data && res.data.message ) || 'Could not update the request. Please try again.';
            if ( window.bnToast ) window.bnToast( msg, 'error' );
            // Decided elsewhere (404/409): the row is stale, so drop it below.
            const stale = res && ( 404 === res.status || 409 === res.status );
            if ( ! stale ) {
                if ( row ) row.querySelectorAll( 'button' ).forEach( ( b ) => { b.disabled = false; } );
                return;
            }
        }
        if ( ! row ) return;
        const list = row.parentNode;
        row.remove();
        if ( list && ! list.querySelector( '[data-jt-pending-row]' ) ) {
            const section = list.closest( '.jt-pending-requests' );
            if ( section ) section.remove();
        }
    } );
}

/**
 * Copy text to the clipboard, resolving true on success.
 *
 * navigator.clipboard.writeText rejects whenever the browser blocks the write
 * (HTTP pages, iframe permission-policy, older engines behind a flag), so the
 * legacy hidden-textarea + execCommand path stays as the fallback. One
 * implementation serves the share dropdown and the invite panel — this was
 * inlined in the share dropdown until the invite panel needed it too.
 *
 * @param {string} text Text to place on the clipboard.
 * @return {Promise<boolean>} Whether the copy succeeded.
 */
async function jtCopyText( text ) {
    try {
        if ( navigator.clipboard && navigator.clipboard.writeText ) {
            await navigator.clipboard.writeText( text );
            return true;
        }
        const ta = document.createElement( 'textarea' );
        ta.value = text;
        ta.setAttribute( 'readonly', '' );
        ta.style.position = 'absolute';
        ta.style.left = '-9999px';
        document.body.appendChild( ta );
        ta.select();
        const ok = !! ( document.execCommand && document.execCommand( 'copy' ) );
        document.body.removeChild( ta );
        return ok;
    } catch ( _err ) {
        return false;
    }
}

// ── Space invite links (space-members admin panel) ─────────────────────────
// The panel's translated strings ride on data-* attributes of the section
// rather than window.jetonomyData.i18n: the rows are built here client-side
// after a generate, and the server is the only place that can translate.

/**
 * Render one invite row, matching the SSR markup in
 * templates/views/space-members.php exactly.
 *
 * @param {Element} panel  The [data-jt-invite-panel] section (carries i18n).
 * @param {Object}  invite REST invite payload.
 * @return {Element} The <li> row, not yet attached.
 */
function jtBuildInviteRow( panel, invite ) {
    const d = panel.dataset;
    const li = document.createElement( 'li' );
    li.className = 'jt-invite-item';
    li.setAttribute( 'data-jt-invite-row', '' );
    li.setAttribute( 'data-invite-id', String( invite.id ) );

    const main = document.createElement( 'div' );
    main.className = 'jt-invite-main';

    const code = document.createElement( 'code' );
    code.className = 'jt-invite-url';
    code.textContent = invite.invite_url;
    main.appendChild( code );

    const meta = document.createElement( 'div' );
    meta.className = 'jt-invite-meta';

    const uses = document.createElement( 'span' );
    const used = String( invite.use_count || 0 );
    uses.textContent = invite.max_uses > 0
        ? ( d.jtUsesFormat || 'Uses: %1$s of %2$s' ).replace( '%1$s', used ).replace( '%2$s', String( invite.max_uses ) )
        : ( d.jtUsesUnlimitedFormat || 'Uses: %s' ).replace( '%s', used );
    meta.appendChild( uses );

    const exp = document.createElement( 'span' );
    if ( invite.expires_at ) {
        // expires_label is formatted server-side in the site timezone; the
        // browser's own timezone would shift the date.
        exp.textContent = ( d.jtExpiresFormat || 'Expires %s' ).replace( '%s', invite.expires_label || invite.expires_at );
    } else {
        exp.textContent = d.jtNoExpiry || 'No expiry';
    }
    meta.appendChild( exp );
    main.appendChild( meta );
    li.appendChild( main );

    const actions = document.createElement( 'div' );
    actions.className = 'jt-invite-actions';

    const copy = document.createElement( 'button' );
    copy.type = 'button';
    copy.className = 'jt-btn jt-btn-sm jt-btn-ghost';
    copy.setAttribute( 'aria-label', d.jtCopyAria || 'Copy invite link' );
    copy.setAttribute( 'data-jt-invite-url', invite.invite_url );
    copy.setAttribute( 'data-wp-on--click', 'actions.copyInviteLink' );
    copy.textContent = d.jtCopyLabel || 'Copy';
    actions.appendChild( copy );

    const revoke = document.createElement( 'button' );
    revoke.type = 'button';
    revoke.className = 'jt-btn jt-btn-sm jt-btn-ghost jt-invite-revoke';
    revoke.setAttribute( 'aria-label', d.jtRevokeAria || 'Revoke invite link' );
    revoke.setAttribute( 'data-wp-on--click', 'actions.revokeInvite' );
    revoke.textContent = d.jtRevokeLabel || 'Revoke';
    actions.appendChild( revoke );

    li.appendChild( actions );
    return li;
}

/**
 * Show / clear the panel's error line.
 *
 * @param {Element} panel   The invite panel.
 * @param {string}  message Message, or '' to hide.
 */
function jtInviteError( panel, message ) {
    const box = panel && panel.querySelector( '[data-jt-invite-error]' );
    if ( ! box ) return;
    box.textContent = message || '';
    box.hidden = ! message;
}

function jtSetCoverPreview( form, url ) {
    const value  = form.querySelector( '[data-jt-cover-value]' );
    const prev   = form.querySelector( '[data-jt-cover-preview]' );
    const remove = form.querySelector( '[data-jt-cover-remove]' );
    if ( value ) value.value = url;
    if ( ! prev ) return;
    if ( url ) {
        prev.hidden = false;
        let img = prev.querySelector( 'img' );
        if ( ! img ) { img = document.createElement( 'img' ); img.alt = ''; prev.appendChild( img ); }
        img.src = url;
        if ( remove ) remove.hidden = false;
    } else {
        prev.hidden = true;
        if ( remove ) remove.hidden = true;
        const existing = prev.querySelector( 'img' );
        if ( existing ) existing.remove();
    }
}

/**
 * Set a vote button's ON state.
 *
 * The class and the accessible state have to move together. Six call sites
 * (optimistic apply, server reconcile and revert, for each of up and down) each
 * toggled the class on its own and none of them touched aria-pressed, so a
 * screen-reader user was told nothing at all when a vote registered - the state
 * was carried by colour only, which is also what WCAG 1.4.1 is about. Mirrors
 * setBookmarked() in the bookmark action.
 *
 * @param {Element|null|undefined} el Vote button.
 * @param {boolean}                on Whether the viewer's vote is on this button.
 */
/**
 * One confirmation toast per vote, for topics and replies alike, saying what
 * happened: added or taken back. A repeat of the same message within 2s is dropped.
 *
 * @param {Object} data REST vote response ({ action: 'created'|'updated'|'removed' }).
 */
function jetonomyVoteToast( data ) {
    if ( ! window.bnToast ) return;
    const i18n = state.i18n || {}; // Module-level store state; only read on click, after init.
    const msg  = data && data.action === 'removed'
        ? ( i18n.voteRemoved || 'Vote removed' )
        : ( i18n.voteRecorded || 'Vote added' );
    // Drop only a repeat of the same message; "added" then "removed" both show.
    if ( window._jetonomyVoteToasted === msg ) return;
    window.bnToast( msg );
    window._jetonomyVoteToasted = msg;
    setTimeout( () => { if ( window._jetonomyVoteToasted === msg ) window._jetonomyVoteToasted = false; }, 2000 );
}

let jtFieldErrorSeq = 0;

// Follow toggles with a request in flight ('space:2', 'post:9'). A second click before the first
// request settles is ignored, so it cannot read the subscription before the first write commits.
const jtFollowBusy = new Set();

/**
 * Tie a validation message to the field it is about. The field gets
 * aria-invalid and aria-describedby pointing at the message (the field's own
 * describedby ids are kept), and focus, so a screen-reader user lands on the
 * field and hears what is wrong. The first edit to the field undoes both and
 * runs onFix, which clears the message.
 *
 * @param {Element|null} field  The input, textarea, select or contenteditable.
 * @param {Element|null} errEl  The element that shows the message.
 * @param {Function}     [onFix] Clears the message.
 */
function jtFlagField( field, errEl, onFix ) {
    if ( ! field || ! errEl ) return;
    if ( ! errEl.id ) errEl.id = `jt-field-error-${ ++jtFieldErrorSeq }`;
    const own = ( field.getAttribute( 'aria-describedby' ) || '' ).split( /\s+/ ).filter( ( id ) => id && id !== errEl.id );
    field.setAttribute( 'aria-describedby', [ ...own, errEl.id ].join( ' ' ) );
    field.setAttribute( 'aria-invalid', 'true' );
    // After the message renders, so the field is read with its description.
    requestAnimationFrame( () => field.focus() );
    const clear = () => {
        field.removeEventListener( 'input', clear );
        field.removeEventListener( 'change', clear );
        field.removeAttribute( 'aria-invalid' );
        if ( own.length ) field.setAttribute( 'aria-describedby', own.join( ' ' ) );
        else field.removeAttribute( 'aria-describedby' );
        if ( onFix ) onFix();
    };
    field.addEventListener( 'input', clear );
    field.addEventListener( 'change', clear );
}
// Pro's composers (the poll builder) flag their fields the same way.
window.jetonomyFlagField = jtFlagField;

/**
 * Wrap an inline editor body in the composer's own toolbar (cloned from the page's
 * #jt-editor-bar-template, the same markup as a new post) and bind it through composer.js.
 * Returns the wrapper to append; without the template the bare body is returned.
 *
 * @param {HTMLElement} editable The contenteditable body.
 * @return {HTMLElement} The `.jt-editor` wrapper, or `editable` itself when no toolbar is available.
 */
function jtWithEditorToolbar( editable ) {
    const tpl = document.getElementById( 'jt-editor-bar-template' );
    if ( ! tpl || typeof window.jetonomyBindEditor !== 'function' ) return editable;
    const wrap = document.createElement( 'div' );
    wrap.className = 'jt-editor';
    wrap.append( tpl.content.cloneNode( true ), editable );
    window.jetonomyBindEditor( wrap );
    return wrap;
}

/**
 * Show an empty-body error under an inline editor (topic or reply edit in place),
 * tied to the editable. Reuses one message element per editor.
 *
 * @param {Element} editable The contenteditable.
 */
function jtInlineEditorEmpty( editable ) {
    let errEl = editable.parentNode.querySelector( ':scope > .jt-inline-edit-error' );
    if ( ! errEl ) {
        errEl = document.createElement( 'p' );
        errEl.className = 'jt-form-error jt-inline-edit-error';
        errEl.setAttribute( 'role', 'alert' );
        editable.after( errEl );
    }
    errEl.hidden = false;
    errEl.textContent = state.i18n?.editEmpty || 'Add some text before saving.';
    jtFlagField( editable, errEl, () => { errEl.hidden = true; errEl.textContent = ''; } );
}

/**
 * Light the arrows for the vote the member really has, when the response says (user_vote: 1, -1 or 0).
 *
 * Two requests from one member can cross (up in one tab, down in another): the loser's own click says which arrow it
 * pressed, but the stored vote is the other one. Every vote response carries `user_vote`, so the response alone decides.
 *
 * @param {Object}      data   REST vote response.
 * @param {HTMLElement} upEl   The upvote button, or null.
 * @param {HTMLElement} downEl The downvote button, or null.
 */
function jetonomyShowStoredVote( data, upEl, downEl ) {
    const vote = data && typeof data.user_vote === 'number' ? data.user_vote : 0;
    jetonomySetVoted( upEl, vote > 0 );
    jetonomySetVoted( downEl, vote < 0 );
}

function jetonomySetVoted( el, on ) {
    if ( ! el ) return;
    el.classList.toggle( 'voted', !! on );
    el.setAttribute( 'aria-pressed', on ? 'true' : 'false' );
    // The name stays put (jetonomy_vote_attrs()); aria-pressed is the state.
}

/**
 * Plural-aware translation for counts shown by the app.
 *
 * view.js is a script module, so it cannot take wp_set_script_translations();
 * the page passes the app's translations as state.localeData and they are
 * loaded into wp.i18n just below the store, which knows every plural form of
 * the site's language. Without wp.i18n it falls back to English's two forms.
 *
 * @param {string} single Singular form (contains %s for the number).
 * @param {string} plural Plural form.
 * @param {number} n      Count.
 * @param {string} domain Text domain.
 * @return {string} The form for n, number not yet substituted.
 */
const _n = ( single, plural, n, domain ) => {
    // Pass-through wrapper: every caller hands it literal strings and the
    // 'jetonomy' domain, which is what the string extractors read.
    // eslint-disable-next-line @wordpress/i18n-text-domain, @wordpress/i18n-no-variables
    const translated = window.wp?.i18n?._n ? window.wp.i18n._n( single, plural, n, domain ) : single;
    // Still untranslated: wp.i18n then picks the language's first form for every
    // count (one-form languages such as Japanese read "3 reply"), so use English's
    // rule on the English source, as PHP's _n() does.
    return ( translated === single || translated === plural ) ? ( 1 === n ? single : plural ) : translated;
};

// Handlers that delete nodes by hand inside the router region (resolve a flag,
// approve, remove a bookmark) leave the router's virtual DOM pointing at nodes
// that are gone, and the next soft navigation patches the new page into them:
// the Trash tab after a Remove rendered its count but an empty list. Once that
// has happened, the next navigation is a full page load. Removals the router
// makes itself are discarded right after each navigation (takeRecords).
let regionDirty = false;
// The runtime itself drops HTML comments (icons carry a licence one) when a page starts, and never tracks them.
const removedByHand = ( records ) => records.some( ( r ) => [ ...r.removedNodes ].some( ( n ) => Node.COMMENT_NODE !== n.nodeType ) );
// window.jetonomyRest.writes at the last soft navigation.
let seenWrites = 0;
const regionObserver = 'undefined' !== typeof MutationObserver
    ? new MutationObserver( ( records ) => {
        if ( removedByHand( records ) ) regionDirty = true;
    } )
    : null;
const watchRegion = () => {
    const region = document.querySelector( '[data-wp-router-region="jetonomy/main"]' );
    if ( ! regionObserver || ! region ) return;
    regionObserver.disconnect();
    regionObserver.observe( region, { childList: true, subtree: true } );
};
watchRegion();

// A page without the forum region (the login page, once a login has ended) cannot be
// swapped in: the router takes the old view away and leaves nothing. Load it in full.
const reloadWithoutRegion = () => {
    if ( document.querySelector( '[data-wp-router-region="jetonomy/main"]' ) ) return false;
    window.location.reload();
    return true;
};

// The page the region shows, so a Back between two #fragments of one page is not a page change.
const pageKey = () => window.location.pathname + window.location.search;
let shownPage = pageKey();

// Every swap of the region ends here: a click, Back, Forward or a reload after a write.
const afterSwap = () => {
    shownPage = pageKey();
    // The swap was the router's own work, not a hand edit, so the next click stays soft.
    regionDirty = false;
    watchRegion();
    if ( regionObserver ) regionObserver.takeRecords();
    // The top nav is outside the region. The phone bar's active tab is recomputed by header.js (syncMobileTabs),
    // which knows that a topic or space page belongs to Spaces and not just an exact path match.
    document.querySelectorAll( '.jt-community-nav-links a' ).forEach( ( a ) => {
        a.classList.toggle( 'active', a.pathname === window.location.pathname );
    } );
    // The iAPI store auto-hydrates swapped content, but classic content scripts (Load More, link previews)
    // bind on page load and don't observe the swap. Fire a hook they re-init from.
    document.dispatchEvent( new CustomEvent( 'jetonomy:navigated', { detail: { href: window.location.href } } ) );
};

// Re-render the router region at the current URL, from the server unless its cached copy is still good.
const reloadRegion = async ( force = true ) => {
    const router = await import( '@wordpress/interactivity-router' );
    await router.actions.navigate( window.location.href, { force, replace: true } );
    if ( reloadWithoutRegion() ) return;
    afterSwap();
};

// Back and Forward: the router's own handler repaints the page but does not say when it is done.
// After a write its cached copy is out of date, so fetch the page again.
window.addEventListener( 'popstate', () => {
    if ( pageKey() !== shownPage && document.querySelector( '[data-wp-router-region="jetonomy/main"]' ) ) {
        reloadRegion( ( window.jetonomyRest?.writes || 0 ) !== seenWrites );
    }
} );

const { state, actions } = store( 'jetonomy', {
    state: {
        // Post vote scores (populated from server state)
        postScores: {},
        // Reply vote scores
        replyScores: {},
        // Current sort
        // Loading states
        isLoading: false,
        composerReplyTo: null,
        // Threaded reply-to tracking
        replyToId: null,
        replyToAuthor: '',
        // Form submission state. submitLabel intentionally omitted from
        // the JS defaults so the SSR value set via wp_interactivity_state
        // (which is type-aware: "Post Question" / "Submit Idea" /
        // "Post Status" / "Post Topic" depending on the space type)
        // survives hydration.
        isSubmitting: false,
        // Publish mode dropdown open/closed
        publishMenuOpen: false,
        // Nonce for API calls
        get nonce() {
            return state._nonce || '';
        },

        // Localized label for the threaded-reply toggle button. Reads this
        // element's context (collapsed + childCount) and state.i18n so the
        // button translates (was inline English in the data-wp-text expr).
        // Sub-category chips: the panel (or chevron) whose subId is the one
        // open in the shared wrapper context.
        get isSubOpen() {
            const ctx = getContext() || {};
            return !! ctx.subId && ctx.openSub === ctx.subId;
        },

        get threadToggleLabel() {
            const ctx  = getContext() || {};
            const i18n = state.i18n || {};
            const n    = Number( ctx.childCount ) || 0;
            if ( ctx.collapsed ) {
                const noun  = state.replyNoun;
                const label = ( noun
                    ? ( i18n.showCount || 'Show %s' ).replace( '%s', n + ' ' + ( 1 === n ? noun[ 0 ] : noun[ 1 ] ) )
                    // jt-terms-ok: only reached when the reply noun is not renamed (full plural forms).
                    : /* translators: %s: number of replies. */ _n( 'Show %s reply', 'Show %s replies', n, 'jetonomy' ).replace( '%s', String( n ) ) );
                return '+ ' + label;
            }
            return '\u2212 ' + ( i18n.hideReplies || 'Hide replies' );
        },
    },

    actions: {
        // ── Client-side navigation (Phase 2) ──
        //
        // Delegated from data-wp-on--click on #jetonomy-app: every internal link
        // click bubbles here. We swap the [data-wp-router-region="jetonomy/main"]
        // content via the iAPI router ONLY for routes served by the always-present
        // global bundle (Rail B); anything needing a per-route script (post view
        // -> prismjs, forms, moderation, messages, notifications, edit screens)
        // falls through to a normal full-page load. The real <a href> is always
        // preserved, so JS-off, router errors, and modified clicks all degrade to
        // classic navigation — a link is never left dead.
        *navigate( event ) {
            const link = event.target?.closest?.( 'a' );
            const href = link?.href;
            if ( ! href ) return;
            // Respect any handler that already claimed this click. A direct
            // listener (e.g. Load More's fetch-and-append, which preventDefaults)
            // fires before this delegated handler on #jetonomy-app, so bailing on
            // defaultPrevented stops us double-handling content links that own
            // their own behaviour.
            if ( event.defaultPrevented ) return;
            // Ignore in-page anchors and JS-hook links (href="#" / "#foo"):
            // the skip-link, search-overlay toggle, dropdown triggers and user
            // menu all use those and have their own handlers.
            const rawHref = link.getAttribute( 'href' );
            if ( ! rawHref || '#' === rawHref.charAt( 0 ) ) return;
            // Let the browser handle new-tab / modified / download / cross-origin.
            if (
                event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ||
                event.button !== 0 ||
                link.hasAttribute( 'download' ) ||
                ( link.target && link.target !== '_self' ) ||
                link.origin !== window.location.origin
            ) {
                return;
            }
            // Rail B route guard: only client-nav routes that need nothing beyond
            // the global bundle. Resolve the path relative to the community base.
            const base = ( state.communityBase || '' )
                .replace( /^https?:\/\/[^/]+/, '' )
                .replace( /\/+$/, '' );
            let rest = link.pathname;
            if ( base && rest.indexOf( base ) === 0 ) {
                rest = rest.slice( base.length );
            } else if ( base ) {
                // Off-base link (e.g. a BuddyPress "back to group" URL like
                // /groups/foo/). It is same-origin and unmodified, but it is NOT
                // a Jetonomy route — let the browser do a full-page navigation
                // instead of pulling it into the app shell via the iAPI router.
                return;
            }
            rest = rest.replace( /^\/+|\/+$/g, '' );
            const seg = '' === rest ? [] : rest.split( '/' );
            // Every route now runs on the global iAPI store (declarative; the
            // router re-hydrates on navigation) EXCEPT the two rich-editor pages:
            //   - single topic  (/s/{slug}/t/{slug}/)  reply composer + Prism
            //   - new post       (/s/{slug}/new/)       topic composer
            // Their editor scripts (composer.js, vendor Prism) bind on load and
            // don't re-init on client nav, and full-loading an editor page is the
            // right call anyway (clean editor + highlighter init). So those two
            // full-load; default is client-side navigation — no allow-list to keep.
            const editorRoute = 's' === seg[ 0 ] && [ 't', 'new' ].includes( seg[ 2 ] );
            if ( editorRoute ) return; // full-page load
            if ( regionDirty || ( regionObserver && removedByHand( regionObserver.takeRecords() ) ) ) return; // full-page load
            event.preventDefault();
            try {
                const router = yield import( '@wordpress/interactivity-router' );
                // The router reuses pages it fetched before. After a write (a
                // dismissed flag, an approved request, a read notification)
                // those copies are out of date, so fetch this one fresh.
                const writes = window.jetonomyRest?.writes || 0;
                yield router.actions.navigate( href, writes !== seenWrites ? { force: true } : {} );
                if ( reloadWithoutRegion() ) return;
                seenWrites = writes;
                afterSwap();

                // A11y: move focus + scroll to the freshly-swapped region so
                // keyboard + screen-reader users land on the new content.
                const region = document.querySelector( '[data-wp-router-region="jetonomy/main"]' );
                if ( region ) {
                    if ( ! region.hasAttribute( 'tabindex' ) ) {
                        region.setAttribute( 'tabindex', '-1' );
                    }
                    region.focus( { preventScroll: true } );
                }
                // Honour a destination fragment (#notification-preferences,
                // #jt-badges, #digest-preferences, …) on soft navigation. A full
                // page load scrolls to the hash automatically; a region swap does
                // NOT, so without this EVERY in-app deep-link with a fragment
                // lands at the top of the new page (e.g. the
                // Notifications "Settings" button). scroll-margin-top on the
                // target clears the sticky header. Falls back to top when there
                // is no fragment or nothing matches.
                var jtHash = window.location.hash;
                var jtScrolled = false;
                if ( jtHash && jtHash.length > 1 ) {
                    try {
                        var jtTarget = document.querySelector( jtHash );
                        if ( jtTarget ) {
                            jtTarget.scrollIntoView();
                            jtScrolled = true;
                        }
                    } catch ( e ) {
                        // Malformed selector in the hash - ignore, fall back to top.
                    }
                }
                if ( ! jtScrolled ) {
                    window.scrollTo( 0, 0 );
                }
            } catch ( e ) {
                window.location.href = href; // never strand the user
            }
        },
        // ── Space members: role change + ban ──
        // Declarative replacement for the former classic space-members.js. Lives
        // in the global store so it loads on every route and the router
        // re-hydrates the directives on client navigation — no per-route script.
        *changeMemberRole() {
            const select  = getElement().ref;
            const spaceId = select.getAttribute( 'data-space-id' );
            const userId  = select.getAttribute( 'data-user-id' );
            const role    = select.value;
            const prev    = select.getAttribute( 'data-prev-role' ) || '';
            if ( ! spaceId || ! userId || ! role || prev === role ) return;

            const i18n   = ( window.jetonomyData && window.jetonomyData.i18n ) || {};
            const labels = i18n.roleLabels || { member: 'Member', moderator: 'Moderator', admin: 'Admin' };
            const row    = select.closest( '.jt-member-item' );
            const nameEl = row && row.querySelector( '.jt-member-name, .jt-member-display-name, [data-member-name]' );
            const name   = nameEl ? nameEl.textContent.trim() : '';

            const confirmBody = ( i18n.confirmRoleChange || 'Change %name% from %from% to %to%?' )
                .replace( '%name%', name || i18n.thisMember || 'this member' )
                .replace( '%from%', labels[ prev ] || prev )
                .replace( '%to%', labels[ role ] || role );
            const confirmed = yield jetonomyConfirm( confirmBody, {
                title: i18n.confirmRoleChangeTitle || 'Change role',
                confirmLabel: i18n.confirmLabel || 'Change role',
                cancelLabel: i18n.cancelLabel || 'Cancel',
            } );
            if ( ! confirmed ) { select.value = prev; return; }

            const oldErr = row && row.querySelector( '.jt-member-role-error' );
            if ( oldErr ) oldErr.remove();
            select.disabled = true;

            const res = yield window.jetonomyRest.restFetch( '/spaces/' + spaceId + '/members/' + userId, {
                method: 'PATCH',
                body: { role },
            } );
            select.disabled = false;
            if ( ! res.ok ) {
                select.value = prev;
                if ( row ) {
                    const p = document.createElement( 'p' );
                    p.className = 'jt-member-role-error';
                    p.setAttribute( 'role', 'alert' );
                    p.textContent = ( res.data && res.data.message ) || i18n.roleUpdateFailed || 'Could not update role. Please try again.';
                    row.appendChild( p );
                }
                return;
            }
            if ( row ) {
                let badge = row.querySelector( '.jt-member-badge' );
                if ( 'moderator' === role || 'admin' === role ) {
                    if ( ! badge ) {
                        badge = document.createElement( 'span' );
                        badge.className = 'jt-badge-accent jt-member-badge';
                        const anchor = row.querySelector( '.jt-member-role-select' );
                        if ( anchor ) anchor.parentNode.insertBefore( badge, anchor );
                        else row.appendChild( badge );
                    }
                    badge.textContent = labels[ role ] || role;
                } else if ( badge ) {
                    badge.remove();
                }
            }
            select.setAttribute( 'data-prev-role', role );
        },

        *banMember() {
            const btn     = getElement().ref;
            const spaceId = btn.getAttribute( 'data-space-id' );
            const userId  = btn.getAttribute( 'data-user-id' );
            const name    = btn.getAttribute( 'data-user-name' );
            if ( ! spaceId || ! userId ) return;

            const i18n    = ( window.jetonomyData && window.jetonomyData.i18n ) || {};
            const banBody = ( i18n.banConfirmFormat || 'Ban %s from this space? They will lose access to its posts and replies until you lift the ban.' ).replace( '%s', name || '' );
            const ok = yield jetonomyConfirm( banBody, {
                title: i18n.banMemberTitle || 'Ban member',
                confirmLabel: i18n.banLabel || 'Ban',
                danger: true,
            } );
            if ( ! ok ) return;

            btn.disabled = true;
            const res = yield window.jetonomyRest.restFetch( '/moderation/ban', {
                method: 'POST',
                body: { user_id: parseInt( userId, 10 ), space_id: parseInt( spaceId, 10 ), type: 'space_ban' },
            } );
            // Reload so the row re-renders server-side: Banned badge + Lift ban.
            moderationDone( btn, res, ( i18n.bannedFormat || '%s has been banned.' ).replace( '%s', name || '' ), i18n.banFailed );
        },

        // ── Member moderation from a profile (frontend; site moderators) ──
        // Site-wide ban or silence a member from their profile page. Mirrors
        // banMember (space_ban) but sends type global_ban / silence with no
        // space_id. The template only renders the control when the ban is
        // allowed; the server re-checks and guards self/admin/moderator bans.
        *restrictMember() {
            const btn    = getElement().ref;
            const userId = btn.getAttribute( 'data-user-id' );
            const name   = btn.getAttribute( 'data-user-name' );
            const type   = btn.getAttribute( 'data-restrict-type' ) || 'global_ban';
            if ( ! userId ) return;

            const i18n      = ( window.jetonomyData && window.jetonomyData.i18n ) || {};
            const isSilence = 'silence' === type;
            const bodyTpl   = isSilence
                ? ( i18n.silenceConfirmFormat || 'Silence %s? They stay in the community but cannot post, reply, or file reports until you lift it.' )
                : ( i18n.banSiteConfirmFormat || 'Ban %s from the whole community? They can no longer post, reply, or vote anywhere until you lift the ban.' );
            const ok = yield jetonomyConfirm( bodyTpl.replace( '%s', name || '' ), {
                title: isSilence ? ( i18n.silenceTitle || 'Silence member' ) : ( i18n.banSiteTitle || 'Ban member' ),
                confirmLabel: isSilence ? ( i18n.silenceLabel || 'Silence' ) : ( i18n.banLabel || 'Ban' ),
                danger: true,
            } );
            if ( ! ok ) return;

            btn.disabled = true;
            const res = yield window.jetonomyRest.restFetch( '/moderation/ban', {
                method: 'POST',
                body: { user_id: parseInt( userId, 10 ), type },
            } );
            // Reload so the profile re-renders the badge + Lift control server-side.
            moderationDone( btn, res, ( isSilence ? ( i18n.silencedFormat || '%s has been silenced.' ) : ( i18n.bannedFormat || '%s has been banned.' ) ).replace( '%s', name || '' ), i18n.banFailed );
        },
        *liftRestriction() {
            const btn = getElement().ref;
            const rid  = btn.getAttribute( 'data-restriction-id' );
            const name = btn.getAttribute( 'data-user-name' );
            if ( ! rid ) return;

            const i18n = ( window.jetonomyData && window.jetonomyData.i18n ) || {};
            const ok = yield jetonomyConfirm(
                ( i18n.liftConfirmFormat || 'Lift the restriction on %s? They regain full access right away.' ).replace( '%s', name || '' ),
                { title: i18n.liftTitle || 'Lift restriction', confirmLabel: i18n.liftLabel || 'Lift restriction' }
            );
            if ( ! ok ) return;

            btn.disabled = true;
            const res = yield window.jetonomyRest.restFetch( '/moderation/ban/' + parseInt( rid, 10 ), { method: 'DELETE' } );
            moderationDone( btn, res, ( i18n.liftedFormat || 'The restriction on %s has been lifted.' ).replace( '%s', name || '' ), i18n.liftFailed );
        },

        // ── My Subscriptions page ──
        *unsubscribeRow() {
            const btn = getElement().ref;
            const sid = btn.getAttribute( 'data-subscription-id' );
            if ( ! sid ) return;

            if ( ! ( yield jetonomyConfirm( btn.getAttribute( 'data-confirm' ) || 'Unfollow?' ) ) ) return;

            btn.disabled = true;
            const res = yield window.jetonomyRest.restFetch( '/subscriptions/' + parseInt( sid, 10 ), { method: 'DELETE' } );
            if ( ! res.ok ) { btn.disabled = false; return; }
            // Remove the row in place; reload only when the group emptied so
            // the empty-state / heading logic re-renders server-side.
            const row  = btn.closest( '.jt-subs-row' );
            const list = row && row.closest( '.jt-subs-list' );
            if ( row ) row.remove();
            if ( list && ! list.querySelector( '.jt-subs-row' ) ) window.location.reload();
        },

        // ── Follow every readable space (queued job, no notifications) ──
        *followAllSpaces() {
            const btn = getElement().ref;
            if ( ! ( yield jetonomyConfirm( state.i18n?.followAllConfirm || 'Follow every space you can read?' ) ) ) return;

            btn.disabled = true;
            const res = yield window.jetonomyRest.restFetch( '/subscriptions/follow-all-spaces', { method: 'POST', body: {} } );
            if ( ! res.ok ) {
                btn.disabled = false;
                if ( window.bnToast ) window.bnToast( ( res.data && res.data.message ) || state.i18n?.followAllFailed || 'Could not follow them. Please try again.', 'error' );
                return;
            }
            if ( window.bnToast ) window.bnToast( state.i18n?.followAllQueued || 'Following your spaces. Reload in a moment.' );
        },

        // ── Private replies (1.8.1) ──
        *toggleReplyPrivacy() {
            const btn = getElement().ref;
            const rid = btn.getAttribute( 'data-reply-id' );
            if ( ! rid ) return;
            const makePrivate = '1' !== btn.getAttribute( 'data-private' );

            btn.disabled = true;
            const res = yield window.jetonomyRest.restFetch( '/replies/' + parseInt( rid, 10 ), {
                method: 'PATCH',
                body: { is_private: makePrivate },
            } );
            if ( ! res.ok ) { btn.disabled = false; return; }
            window.location.reload();
        },

        // ── Join requests (space-members mod panel) ──
        *approveJoinRequest() {
            yield jtModerateJoinRequest( getElement().ref, 'approve' );
        },
        *denyJoinRequest() {
            const btn  = getElement().ref;
            const i18n = ( window.jetonomyData && window.jetonomyData.i18n ) || {};
            const ok = yield jetonomyConfirm(
                i18n.denyJoinBody || 'Deny this join request? The member can request again later.',
                { title: i18n.denyJoinTitle || 'Deny request', confirmLabel: i18n.denyLabel || 'Deny', danger: true }
            );
            if ( ! ok ) return;
            yield jtModerateJoinRequest( btn, 'deny' );
        },

        // ── Invite links (space-members admin panel) ──
        // All three use triggerOf(event), not getElement(): a row generated
        // during this page's life is wired by jetonomyHydrateInteractive,
        // which dispatches from outside the IA render scope where
        // getElement() has nothing to return.
        *generateInvite( event ) {
            const btn   = triggerOf( event );
            const panel = btn && btn.closest( '[data-jt-invite-panel]' );
            if ( ! panel ) return;

            const spaceId  = parseInt( panel.getAttribute( 'data-space-id' ), 10 );
            const maxInput = panel.querySelector( '[data-jt-invite-max-uses]' );
            const expInput = panel.querySelector( '[data-jt-invite-expires]' );
            if ( ! spaceId ) return;

            jtInviteError( panel, '' );
            btn.disabled = true;

            const body = { max_uses: Math.max( 0, parseInt( maxInput && maxInput.value, 10 ) || 0 ) };
            if ( expInput && expInput.value ) body.expires_at = expInput.value;

            const res = yield window.jetonomyRest.restFetch( '/spaces/' + spaceId + '/invite', {
                method: 'POST',
                body,
            } );
            btn.disabled = false;

            if ( ! res || ! res.ok || ! res.data || ! res.data.id ) {
                jtInviteError(
                    panel,
                    ( res && res.data && res.data.message ) || panel.dataset.jtGenerateFailed || 'Could not generate an invite link. Please try again.'
                );
                return;
            }

            const list = panel.querySelector( '[data-jt-invite-list]' );
            const row  = jtBuildInviteRow( panel, res.data );
            if ( list ) list.insertBefore( row, list.firstChild );
            // Newest first, matching InviteLink::list_by_space()'s ORDER BY.
            if ( 'function' === typeof window.jetonomyHydrateInteractive ) {
                window.jetonomyHydrateInteractive( [ row ] );
            }
            const empty = panel.querySelector( '[data-jt-invite-empty]' );
            if ( empty ) empty.hidden = true;
        },

        *copyInviteLink( event ) {
            const btn = triggerOf( event );
            const url = btn && btn.getAttribute( 'data-jt-invite-url' );
            if ( ! url ) return;

            const panel  = btn.closest( '[data-jt-invite-panel]' );
            const labels = ( panel && panel.dataset ) || {};
            const ok     = yield jtCopyText( url );
            if ( ! ok ) {
                jtInviteError( panel, labels.jtCopyFailed || 'Press Ctrl+C to copy the selected link.' );
                return;
            }
            // Confirm in the button itself. A toast is the wrong surface here:
            // there can be several links on screen and the feedback has to say
            // WHICH one landed on the clipboard.
            const original = btn.textContent;
            btn.textContent = labels.jtCopiedLabel || 'Copied';
            setTimeout( () => { btn.textContent = original; }, 2000 );
        },

        *revokeInvite( event ) {
            const btn   = triggerOf( event );
            const row   = btn && btn.closest( '[data-jt-invite-row]' );
            const panel = btn && btn.closest( '[data-jt-invite-panel]' );
            if ( ! row || ! panel ) return;

            const spaceId  = parseInt( panel.getAttribute( 'data-space-id' ), 10 );
            const inviteId = parseInt( row.getAttribute( 'data-invite-id' ), 10 );
            if ( ! spaceId || ! inviteId ) return;

            // Destructive and irreversible — the row is DELETEd, not flagged.
            const confirmed = yield jetonomyConfirm(
                panel.dataset.jtRevokeBody || 'Revoke this invite link?',
                {
                    title: panel.dataset.jtRevokeTitle || 'Revoke invite link',
                    confirmLabel: panel.dataset.jtRevokeLabel || 'Revoke',
                    danger: true,
                }
            );
            if ( ! confirmed ) return;

            jtInviteError( panel, '' );
            row.querySelectorAll( 'button' ).forEach( ( b ) => { b.disabled = true; } );

            const res = yield window.jetonomyRest.restFetch(
                '/spaces/' + spaceId + '/invites/' + inviteId,
                { method: 'DELETE' }
            );

            // A 404 means the link is already gone — another admin revoked it
            // in a parallel session. The row should still disappear: the user
            // asked for it gone and it IS gone. Only a real failure re-enables.
            if ( ! res || ( ! res.ok && 404 !== res.status ) ) {
                row.querySelectorAll( 'button' ).forEach( ( b ) => { b.disabled = false; } );
                jtInviteError(
                    panel,
                    ( res && res.data && res.data.message ) || panel.dataset.jtRevokeFailed || 'Could not revoke that link. Please try again.'
                );
                return;
            }

            const list = row.parentNode;
            row.remove();
            if ( list && ! list.querySelector( '[data-jt-invite-row]' ) ) {
                const empty = panel.querySelector( '[data-jt-invite-empty]' );
                if ( empty ) empty.hidden = false;
            }
        },

        // ── Space cover image (shared by new-space + edit-space forms) ──
        *uploadCover() {
            const input = getElement().ref;
            const form  = input.closest( 'form' );
            const file  = input.files && input.files[ 0 ];
            if ( ! form || ! file ) return;
            const i18n   = ( window.jetonomyData && window.jetonomyData.i18n ) || {};
            const status = form.querySelector( '[data-jt-cover-status]' );
            if ( status ) status.textContent = i18n.uploading || 'Uploading...';
            const fd = new FormData();
            fd.append( 'file', file );
            input.value = '';
            const res = yield window.jetonomyRest.restFetch( '/media', { method: 'POST', body: fd } );
            if ( ! res.ok || ! res.data || ! res.data.url ) {
                if ( status ) status.textContent = 0 === res.status
                    ? ( i18n.networkError || 'Network error.' )
                    : ( ( res.data && res.data.message ) || i18n.uploadFailed || 'Upload failed.' );
                return;
            }
            jtSetCoverPreview( form, res.data.url );
            if ( status ) {
                status.textContent = i18n.uploaded || 'Uploaded.';
                setTimeout( () => { status.textContent = ''; }, 2000 );
            }
        },
        removeCover() {
            const form = getElement().ref.closest( 'form' );
            if ( form ) jtSetCoverPreview( form, '' );
        },

        // ── Create space (new-space form; declarative, was new-space.js) ──
        *createSpace( event ) {
            event.preventDefault();
            const form   = getElement().ref;
            const errBox = form.querySelector( '[data-jt-error]' );
            const btn    = form.querySelector( 'button[type="submit"]' );
            const i18n   = ( window.jetonomyData && window.jetonomyData.i18n ) || {};
            if ( errBox ) errBox.hidden = true;
            if ( btn ) btn.disabled = true;

            const payload = {};
            new FormData( form ).forEach( ( v, k ) => {
                if ( /^jt_cf\[/.test( k ) ) return; // collected separately
                if ( v ) payload[ k ] = v;
            } );
            const customFields = window.jetonomyCollectCustomFields ? window.jetonomyCollectCustomFields( form ) : {};
            if ( Object.keys( customFields ).length > 0 ) payload.custom_fields = customFields;

            const res = yield window.jetonomyRest.restFetch( '/spaces', { method: 'POST', body: payload } );
            if ( ! res.ok || ! res.data || ! res.data.url ) {
                if ( errBox ) {
                    errBox.textContent = ( res.data && res.data.message ) || i18n.createSpaceFailed || 'Could not create the space. Please try again.';
                    errBox.hidden = false;
                }
                if ( btn ) btn.disabled = false;
                return;
            }
            window.location.href = res.data.url;
        },

        // ── Edit space (edit-space form; declarative, was space-edit.js) ──
        togglePrefixConfig() {
            const toggle = getElement().ref;
            const config = toggle.closest( 'form' )?.querySelector( '[data-jt-prefix-config]' );
            if ( config ) config.hidden = ! toggle.checked;
        },
        addPrefixRow() {
            const list = getElement().ref.closest( 'form' )?.querySelector( '[data-jt-prefix-list]' );
            if ( ! list ) return;
            const i18n = ( window.jetonomyData && window.jetonomyData.i18n ) || {};
            const row = document.createElement( 'div' );
            row.className = 'jt-prefix-row';
            const nameInput = document.createElement( 'input' );
            nameInput.type = 'text';
            nameInput.className = 'jt-input jt-prefix-name';
            nameInput.placeholder = i18n.prefixLabel || 'Label';
            nameInput.maxLength = 50;
            const colorInput = document.createElement( 'input' );
            colorInput.type = 'color';
            colorInput.className = 'jt-prefix-color';
            colorInput.value = '#3B82F6';
            const removeBtn = document.createElement( 'button' );
            removeBtn.type = 'button';
            removeBtn.className = 'jt-btn jt-btn-ghost jt-prefix-remove';
            removeBtn.setAttribute( 'aria-label', i18n.removePrefix || 'Remove prefix' );
            removeBtn.setAttribute( 'data-wp-on--click', 'actions.removePrefixRow' );
            removeBtn.textContent = '×';
            row.appendChild( nameInput );
            row.appendChild( colorInput );
            row.appendChild( removeBtn );
            list.appendChild( row );
            // Wire the new row's remove button (iAPI doesn't hydrate post-boot inserts).
            if ( 'function' === typeof window.jetonomyHydrateInteractive ) {
                window.jetonomyHydrateInteractive( [ row ] );
            }
        },
        // Uses triggerOf (event-based) not getElement(), because dynamically-added
        // rows are wired by jetonomyHydrateInteractive, where getElement() has no
        // IA render scope. triggerOf falls back to event.currentTarget there.
        removePrefixRow( event ) {
            const row = triggerOf( event )?.closest( '.jt-prefix-row' );
            if ( row ) row.remove();
        },
        *saveSpace( event ) {
            event.preventDefault();
            const form     = getElement().ref;
            const errBox   = form.querySelector( '[data-jt-error]' );
            const savedBox = form.querySelector( '[data-jt-saved]' );
            const btn      = form.querySelector( 'button[type="submit"]' );
            const i18n     = ( window.jetonomyData && window.jetonomyData.i18n ) || {};
            if ( errBox ) errBox.hidden = true;
            if ( savedBox ) savedBox.hidden = true;
            if ( btn ) btn.disabled = true;

            const payload = {};
            new FormData( form ).forEach( ( v, k ) => {
                if ( 'posts_per_page' === k || 'enable_prefixes' === k ) return;
                if ( /^jt_cf\[/.test( k ) ) return;
                payload[ k ] = v;
            } );
            const customFields = window.jetonomyCollectCustomFields ? window.jetonomyCollectCustomFields( form ) : {};
            if ( Object.keys( customFields ).length > 0 ) payload.custom_fields = customFields;

            const settings = {};
            const pppEl = form.querySelector( '[name=posts_per_page]' );
            const ppp = pppEl ? pppEl.value.trim() : '';
            settings.posts_per_page = '' === ppp ? '' : parseInt( ppp, 10 );
            const toggle = form.querySelector( '[data-jt-prefix-toggle]' );
            settings.enable_prefixes = toggle && toggle.checked ? 1 : 0;
            const prefixes = [];
            form.querySelectorAll( '.jt-prefix-row' ).forEach( ( row ) => {
                const name = row.querySelector( '.jt-prefix-name' )?.value.trim();
                const color = row.querySelector( '.jt-prefix-color' )?.value;
                if ( name ) prefixes.push( { name, color } );
            } );
            settings.prefixes = prefixes;
            const reqApproval = form.querySelector( '#jt-se-require-approval' );
            settings.require_approval = reqApproval && reqApproval.checked ? 1 : 0;
            const mature = form.querySelector( '#jt-se-mature' );
            settings.mature = mature && mature.checked ? 1 : 0;
            payload.settings = settings;

            const res = yield window.jetonomyRest.restFetch( '/spaces/' + form.dataset.jtSpaceId, {
                method: 'PATCH',
                body: payload,
            } );
            if ( btn ) btn.disabled = false;
            if ( ! res.ok ) {
                if ( errBox ) {
                    errBox.textContent = 0 === res.status
                        ? ( i18n.networkErrorRetry || 'Network error. Please try again.' )
                        : ( ( res.data && res.data.message ) || i18n.saveFailed || 'Could not save changes.' );
                    errBox.hidden = false;
                }
                return;
            }
            if ( savedBox ) {
                savedBox.hidden = false;
                setTimeout( () => { savedBox.hidden = true; }, 2500 );
            }
        },

        // ── Notifications page (declarative; was notifications-page.js) ──
        *markAllNotifsRead( event ) {
            const btn = triggerOf( event );
            if ( ! btn ) return;
            btn.disabled = true;
            const res = yield window.jetonomyRest.restFetch( '/notifications/mark-all-read', { method: 'POST' } );
            if ( ! res.ok ) {
                // Nothing changed on the server: keep the rows unread and say so.
                btn.disabled = false;
                if ( window.bnToast ) window.bnToast( state.i18n?.markReadFailed || 'Could not mark notifications as read.', 'error' );
                return;
            }
            document.querySelectorAll( '[data-jt-notif-list] .jt-notif-item.unread' ).forEach( notifMarkRowRead );
            notifLowerUnreadBadges( null );
            window.jtRefreshUnreadCount?.();
            btn.remove();
        },
        toggleNotifMenu( event ) {
            event.stopPropagation();
            const trigger = triggerOf( event );
            if ( ! trigger ) return;
            const menu = trigger.closest( '[data-jt-notif-menu]' );
            const panel = menu && menu.querySelector( '.jt-notif-item__menu-list' );
            if ( ! panel ) return;
            if ( ! trigger._jtDropdown ) {
                trigger._jtDropdown = window.jetonomySmartDropdown( trigger, panel, {
                    placement: 'bottom-end',
                    group: 'jt-notif',
                    closeOnOutside: true,
                    closeOnEscape: true,
                } );
                panel.style.display = 'none';
            }
            trigger._jtDropdown.toggle();
        },
        *markNotifRead( event ) {
            const trigger = triggerOf( event );
            const row = trigger && trigger.closest( '.jt-notif-item' );
            const id = row && parseInt( row.getAttribute( 'data-jt-notif-id' ), 10 );
            if ( ! id ) return;
            const wasUnread = row.classList.contains( 'unread' );
            const res = yield window.jetonomyRest.restFetch( '/notifications/' + id, { method: 'PATCH' } );
            if ( ! res.ok ) {
                if ( window.bnToast ) window.bnToast( state.i18n?.markReadFailed || 'Could not mark notifications as read.', 'error' );
                return;
            }
            notifMarkRowRead( row );
            if ( wasUnread ) notifLowerUnreadBadges( 1 );
        },
        *deleteNotif( event ) {
            const trigger = triggerOf( event );
            const row = trigger && trigger.closest( '.jt-notif-item' );
            const id = row && parseInt( row.getAttribute( 'data-jt-notif-id' ), 10 );
            if ( ! id ) return;
            // Optimistic remove — re-insert on failure so the user can retry.
            const next = row.nextSibling;
            const parent = row.parentNode;
            row.style.display = 'none';
            const res = yield window.jetonomyRest.restFetch( '/notifications/' + id, { method: 'DELETE' } );
            if ( res.ok ) {
                row.remove();
                notifSetTabCounts( res.data?.counts );
                if ( ! document.querySelector( '[data-jt-notif-list] .jt-notif-item' ) ) {
                    window.location.reload(); // render the server empty state
                }
            } else {
                row.style.display = '';
                if ( parent && next ) parent.insertBefore( row, next );
            }
        },
        // ── Publish a draft / scheduled post now (drafts tab) ──
        *publishDraft( event ) {
            // The draft row is whole-row clickable (opens the draft); keep the
            // button's click from bubbling into that navigation.
            if ( event ) { event.stopPropagation(); event.preventDefault(); }
            const btn = getElement().ref;
            const row = btn.closest( '.jt-row--draft' );
            const id = row && parseInt( row.getAttribute( 'data-jt-post-id' ), 10 );
            if ( ! id || btn.disabled ) return;
            btn.disabled = true;
            const res = yield window.jetonomyRest.restFetch( '/posts/' + id, { method: 'PATCH', body: { status: 'publish' } } );
            if ( res.ok ) {
                // A space that requires approval holds it instead of publishing.
                const held = [ 'pending', 'spam' ].includes( res.data && res.data.status );
                if ( window.bnToast ) window.bnToast( held ? state.i18n?.pendingNotice : ( state.i18n?.draftPublished || 'Published.' ) );
                row.remove();
                // Last draft gone — reload so the server renders the empty state,
                // after the held notice has been on screen long enough to read.
                // ponytail: fixed delay; carry the notice across the reload if it ever needs to persist.
                if ( ! document.querySelector( '.jt-row--draft' ) ) window.setTimeout( () => window.location.reload(), held ? 3000 : 0 );
            } else {
                btn.disabled = false;
                if ( window.bnToast ) window.bnToast( ( res.data && res.data.message ) || state.i18n?.genericError || 'Could not publish.' );
            }
        },
        // ── Move / cancel a scheduled topic's publish time (topic page) ──
        *reschedulePost( event ) {
            if ( event ) event.preventDefault();
            const form = triggerOf( event )?.closest( '.jt-reschedule' ) || getElement().ref;
            const id = form && parseInt( form.getAttribute( 'data-post-id' ), 10 );
            if ( ! id ) return;
            const when = jtScheduleValue( form );
            if ( ! when ) {
                if ( window.bnToast ) window.bnToast( state.i18n?.scheduleDateRequired || 'Please choose a publish date and time.' );
                return;
            }
            const res = yield window.jetonomyRest.restFetch( '/posts/' + id, { method: 'PATCH', body: { published_at: when } } );
            if ( res.ok ) {
                window.location.reload(); // the notice re-renders with the new time
            } else if ( window.bnToast ) {
                window.bnToast( ( res.data && res.data.message ) || state.i18n?.networkError || 'Network error. Please try again.' );
            }
        },
        *cancelSchedule( event ) {
            const btn = triggerOf( event ) || getElement().ref;
            const form = btn && btn.closest( '.jt-reschedule' );
            const id = form && parseInt( form.getAttribute( 'data-post-id' ), 10 );
            if ( ! id ) return;
            if ( ! ( yield confirmButton( btn ) ) ) return;
            btn.disabled = true;
            const res = yield window.jetonomyRest.restFetch( '/posts/' + id, { method: 'PATCH', body: { published_at: '' } } );
            if ( res.ok ) {
                window.location.reload();
                return;
            }
            btn.disabled = false;
            if ( window.bnToast ) window.bnToast( ( res.data && res.data.message ) || state.i18n?.networkError || 'Network error. Please try again.' );
        },
        // Delete my account on the website: the account password, or "I don't know my password" (data-method="email")
        // to have the confirmation link emailed. The page then shows the date and Cancel deletion.
        // Submit (the password, Enter works) or "I don't know my password" (data-method="email").
        *deleteAccount( event ) {
            if ( 'submit' === event.type ) event.preventDefault();
            const el = triggerOf( event );
            const box = el && el.closest( 'form' );
            if ( ! box ) return;
            const btn = 'submit' === event.type ? box.querySelector( 'button[type="submit"]' ) : el;
            const byEmail = 'email' === el.getAttribute( 'data-method' );
            const input = box.querySelector( '[data-jt-delete-password]' );
            const body = byEmail ? { method: 'email' } : { password: input ? input.value : '' };
            btn.disabled = true;
            const res = yield window.jetonomyRest.restFetch( '/account/delete', { method: 'POST', body } );
            if ( res.ok ) {
                // The reload must land on the notice (date + Cancel), not the old scroll position far below it.
                if ( 'scrollRestoration' in window.history ) window.history.scrollRestoration = 'manual';
                window.location.hash = 'account-deletion';
                window.location.reload();
                return;
            }
            btn.disabled = false;
            // Under the password field, read out (a toast was easy to miss).
            const errEl = box.querySelector( '[data-jt-delete-error]' );
            const msg = ( res.data && res.data.message ) || state.i18n?.networkError || 'Network error. Please try again.';
            if ( errEl ) {
                errEl.textContent = msg;
                errEl.hidden = false;
                if ( input && ! byEmail ) input.focus();
            } else if ( window.bnToast ) {
                window.bnToast( msg );
            }
        },
        // Cancel deletion on the website (account deletion's second entry point; the app has the first).
        *cancelAccountDeletion( event ) {
            const btn = triggerOf( event );
            if ( ! btn ) return;
            btn.disabled = true;
            const res = yield window.jetonomyRest.restFetch( '/account/delete/cancel', { method: 'POST' } );
            if ( res.ok ) {
                window.location.reload();
                return;
            }
            btn.disabled = false;
            if ( window.bnToast ) window.bnToast( ( res.data && res.data.message ) || state.i18n?.networkError || 'Network error. Please try again.' );
        },
        toggleNotifSelectAll( event ) {
            const selectAll = triggerOf( event );
            if ( ! selectAll ) return;
            document.querySelectorAll( '[data-jt-notif-list] .jt-notif-cb' ).forEach( ( cb ) => { cb.checked = selectAll.checked; } );
            notifUpdateBulkbar();
        },
        updateNotifSelection() {
            notifUpdateBulkbar();
        },
        *bulkNotifs( event ) {
            const btn = triggerOf( event );
            if ( ! btn ) return;
            const action = btn.getAttribute( 'data-jt-notif-bulk' );
            const ids = [ ...document.querySelectorAll( '[data-jt-notif-list] .jt-notif-cb:checked' ) ]
                .map( ( cb ) => parseInt( cb.value, 10 ) ).filter( ( id ) => id > 0 );
            if ( ! ids.length ) return;
            btn.disabled = true;
            const res = yield window.jetonomyRest.restFetch( '/notifications/bulk', { method: 'POST', body: { action, ids } } );
            btn.disabled = false;
            if ( ! res.ok ) return;
            ids.forEach( ( id ) => {
                const row = document.querySelector( '[data-jt-notif-list] .jt-notif-item[data-jt-notif-id="' + id + '"]' );
                if ( ! row ) return;
                if ( 'delete' === action ) row.remove();
                else notifMarkRowRead( row );
            } );
            notifSetTabCounts( res.data?.counts );
            document.querySelectorAll( '[data-jt-notif-list] .jt-notif-cb:checked' ).forEach( ( cb ) => { cb.checked = false; } );
            const selectAll = document.querySelector( '[data-jt-notif-selectall]' );
            if ( selectAll ) selectAll.checked = false;
            notifUpdateBulkbar();
            if ( ! document.querySelector( '[data-jt-notif-list] .jt-notif-item' ) ) {
                window.location.reload();
            }
        },

        // ── Voting ──
        *voteUp( event ) {
            event.stopPropagation();
            const el = getElement();
            const btnEl = el.ref;
            const postId = btnEl.dataset.postId;
            if ( ! postId ) return;

            const downSibling = btnEl.parentElement?.querySelector( '[data-wp-on\\:click="actions.voteDown"], [data-wp-on--click="actions.voteDown"]' );
            const scoreEl = btnEl.querySelector( '.n' );

            yield window.jetonomyOptimistic.gen( {
                apply: () => {
                    // Optimistic delta: same-button toggle is -1, flipping
                    // from a prior downvote is +2, fresh vote is +1.
                    const current = state.postScores[ postId ] || 0;
                    const wasVoted = btnEl.classList.contains( 'voted' );
                    const downWasVoted = !! downSibling?.classList.contains( 'voted' );
                    let delta = 1;
                    if ( wasVoted ) delta = -1;
                    else if ( downWasVoted ) delta = 2;

                    state.postScores[ postId ] = current + delta;
                    if ( scoreEl ) {
                        scoreEl.style.transform = 'scale(1.3)';
                        setTimeout( () => { scoreEl.style.transform = 'scale(1)'; }, 200 );
                    }
                    return { prevScore: current, wasVoted, downWasVoted };
                },
                fetch: () => window.jetonomyRest.restFetch(
                    `/posts/${ postId }/vote`,
                    { method: 'POST', body: { value: 1 } }
                ),
                onSuccess: ( data ) => {
                    if ( data && data.score !== undefined ) {
                        state.postScores[ postId ] = data.score;
                    }
                    // The server always answers with the member's stored vote; it decides the arrows.
                    jetonomyShowStoredVote( data, btnEl, downSibling );
                    jetonomyVoteToast( data );
                },
                revert: ( snap ) => {
                    state.postScores[ postId ] = snap.prevScore;
                    jetonomySetVoted( btnEl, snap.wasVoted );
                    jetonomySetVoted( downSibling, snap.downWasVoted );
                },
                toastOnError: true,
                errorFallback: state.i18n?.voteFailed || 'Vote failed.',
                lock: btnEl.parentElement,
            } );
        },

        *voteDown( event ) {
            event.stopPropagation();
            const el = getElement();
            const btnEl = el.ref;
            const postId = btnEl.dataset.postId;
            if ( ! postId ) return;

            const upSibling = btnEl.parentElement?.querySelector( '[data-wp-on\\:click="actions.voteUp"], [data-wp-on--click="actions.voteUp"]' );
            const scoreEl = btnEl.querySelector( '.n' );

            yield window.jetonomyOptimistic.gen( {
                apply: () => {
                    // Mirror of voteUp; see comment there.
                    const current = state.postScores[ postId ] || 0;
                    const wasVoted = btnEl.classList.contains( 'voted' );
                    const upWasVoted = !! upSibling?.classList.contains( 'voted' );
                    let delta = -1;
                    if ( wasVoted ) delta = 1;
                    else if ( upWasVoted ) delta = -2;

                    state.postScores[ postId ] = current + delta;
                    if ( scoreEl ) {
                        scoreEl.style.transform = 'scale(1.3)';
                        setTimeout( () => { scoreEl.style.transform = 'scale(1)'; }, 200 );
                    }
                    return { prevScore: current, wasVoted, upWasVoted };
                },
                fetch: () => window.jetonomyRest.restFetch(
                    `/posts/${ postId }/vote`,
                    { method: 'POST', body: { value: -1 } }
                ),
                onSuccess: ( data ) => {
                    if ( data && data.score !== undefined ) {
                        state.postScores[ postId ] = data.score;
                    }
                    // The server always answers with the member's stored vote; it decides the arrows.
                    jetonomyShowStoredVote( data, upSibling, btnEl );
                    jetonomyVoteToast( data );
                },
                revert: ( snap ) => {
                    state.postScores[ postId ] = snap.prevScore;
                    jetonomySetVoted( btnEl, snap.wasVoted );
                    jetonomySetVoted( upSibling, snap.upWasVoted );
                },
                toastOnError: true,
                errorFallback: state.i18n?.voteFailed || 'Vote failed.',
                lock: btnEl.parentElement,
            } );
        },

        *voteReplyUp( event ) {
            event.stopPropagation();
            const btnEl = triggerOf( event );
            if ( ! btnEl ) return;
            const replyId = btnEl.dataset.replyId;
            if ( ! replyId ) return;

            const scoreEl = btnEl.querySelector( '.n' );
            const downSibling = btnEl.parentElement?.querySelector( '[data-wp-on\\:click="actions.voteReplyDown"], [data-wp-on--click="actions.voteReplyDown"]' );

            yield window.jetonomyOptimistic.gen( {
                apply: () => {
                    const current = parseInt( scoreEl?.textContent || '0', 10 );
                    const wasVoted = btnEl.classList.contains( 'voted' );
                    const downWasVoted = !! downSibling?.classList.contains( 'voted' );
                    let delta = 1;
                    if ( wasVoted ) delta = -1;
                    else if ( downWasVoted ) delta = 2;

                    state.replyScores[ replyId ] = current + delta;
                    if ( scoreEl ) {
                        scoreEl.textContent = String( current + delta );
                        scoreEl.style.transform = 'scale(1.3)';
                        setTimeout( () => { scoreEl.style.transform = 'scale(1)'; }, 200 );
                    }
                    return { prevScore: current, wasVoted, downWasVoted };
                },
                fetch: () => window.jetonomyRest.restFetch(
                    `/replies/${ replyId }/vote`,
                    { method: 'POST', body: { value: 1 } }
                ),
                onSuccess: ( data ) => {
                    if ( data && data.score !== undefined ) {
                        state.replyScores[ replyId ] = data.score;
                        if ( scoreEl ) scoreEl.textContent = String( data.score );
                    }
                    // The server always answers with the member's stored vote; it decides the arrows.
                    jetonomyShowStoredVote( data, btnEl, downSibling );
                    jetonomyVoteToast( data );
                },
                revert: ( snap ) => {
                    state.replyScores[ replyId ] = snap.prevScore;
                    if ( scoreEl ) scoreEl.textContent = String( snap.prevScore );
                    jetonomySetVoted( btnEl, snap.wasVoted );
                    jetonomySetVoted( downSibling, snap.downWasVoted );
                },
                toastOnError: true,
                errorFallback: state.i18n?.voteFailed || 'Vote failed.',
                lock: btnEl.parentElement,
            } );
        },

        *voteReplyDown( event ) {
            event.stopPropagation();
            const btnEl = triggerOf( event );
            if ( ! btnEl ) return;
            const replyId = btnEl.dataset.replyId;
            if ( ! replyId ) return;

            const upSibling = btnEl.parentElement?.querySelector( '[data-wp-on\\:click="actions.voteReplyUp"], [data-wp-on--click="actions.voteReplyUp"]' );
            // Score `.n` is rendered inside the UP button only — the DOWN
            // button is icon-only. Read/write through the sibling so the
            // optimistic DOM update is actually visible.
            const scoreEl = upSibling?.querySelector( '.n' );

            yield window.jetonomyOptimistic.gen( {
                apply: () => {
                    const current = parseInt( scoreEl?.textContent || '0', 10 );
                    const wasVoted = btnEl.classList.contains( 'voted' );
                    const upWasVoted = !! upSibling?.classList.contains( 'voted' );
                    let delta = -1;
                    if ( wasVoted ) delta = 1;
                    else if ( upWasVoted ) delta = -2;

                    state.replyScores[ replyId ] = current + delta;
                    if ( scoreEl ) {
                        scoreEl.textContent = String( current + delta );
                        scoreEl.style.transform = 'scale(1.3)';
                        setTimeout( () => { scoreEl.style.transform = 'scale(1)'; }, 200 );
                    }
                    return { prevScore: current, wasVoted, upWasVoted };
                },
                fetch: () => window.jetonomyRest.restFetch(
                    `/replies/${ replyId }/vote`,
                    { method: 'POST', body: { value: -1 } }
                ),
                onSuccess: ( data ) => {
                    if ( data && data.score !== undefined ) {
                        state.replyScores[ replyId ] = data.score;
                        if ( scoreEl ) scoreEl.textContent = String( data.score );
                    }
                    // The server always answers with the member's stored vote; it decides the arrows.
                    jetonomyShowStoredVote( data, upSibling, btnEl );
                    jetonomyVoteToast( data );
                },
                revert: ( snap ) => {
                    // Restore DOM + state from snapshot — this was the
                    // missing revert that caused a bug (stale UI on
                    // failed downvote until refresh).
                    state.replyScores[ replyId ] = snap.prevScore;
                    if ( scoreEl ) scoreEl.textContent = String( snap.prevScore );
                    jetonomySetVoted( btnEl, snap.wasVoted );
                    jetonomySetVoted( upSibling, snap.upWasVoted );
                },
                toastOnError: true,
                errorFallback: state.i18n?.voteFailed || 'Vote failed.',
                lock: btnEl.parentElement,
            } );
        },

        // ── Inline reply edit ──
        editReply( event ) {
            const trigger = triggerOf( event );
            if ( ! trigger ) return;
            const replyId = trigger.dataset.replyId;
            if ( ! replyId ) return;

            const replyCard = trigger.closest( '.jt-reply' );
            if ( ! replyCard ) return;
            if ( replyCard.querySelector( '.jt-reply-editor' ) ) return;

            const bodyEl = replyCard.querySelector( '.jt-reply-body' );
            if ( ! bodyEl ) return;

            // The editor is a contenteditable div seeded with bodyEl.innerHTML (not a
            // <textarea> seeded with innerText, which strips images, links and inline
            // formatting on every edit); innerHTML is submitted on save. Server-
            // side wp_kses_post (Replies_Controller::update_item) still
            // polices which tags survive.
            bodyEl.style.display = 'none';

            const editor = document.createElement( 'div' );
            editor.className = 'jt-reply-editor';
            editor.style.cssText = 'margin:8px 0';

            const editable = document.createElement( 'div' );
            editable.className = 'jt-editor-body jt-reply-editor-body';
            editable.contentEditable = 'true';
            editable.setAttribute( 'role', 'textbox' );
            editable.setAttribute( 'aria-multiline', 'true' );
            editable.setAttribute( 'aria-label', state.i18n?.editReply || 'Edit reply' );
            editable.innerHTML = bodyEl.innerHTML.trim();

            const btnRow = document.createElement( 'div' );
            btnRow.style.cssText = 'display:flex;gap:8px;justify-content:flex-end;margin-top:8px';

            const cancelBtn = document.createElement( 'button' );
            cancelBtn.className = 'jt-btn jt-btn-ghost';
            cancelBtn.textContent = state.i18n?.cancel || 'Cancel';
            cancelBtn.type = 'button';

            const saveBtn = document.createElement( 'button' );
            saveBtn.className = 'jt-btn jt-btn-fill';
            saveBtn.textContent = state.i18n?.save || 'Save';
            saveBtn.type = 'button';

            btnRow.append( cancelBtn, saveBtn );
            editor.append( jtWithEditorToolbar( editable ), btnRow );
            bodyEl.after( editor );
            editable.focus();
            // Caret to end of content (matches editPost behaviour).
            const range = document.createRange();
            range.selectNodeContents( editable );
            range.collapse( false );
            const sel = window.getSelection();
            sel.removeAllRanges();
            sel.addRange( range );

            cancelBtn.addEventListener( 'click', () => {
                editor.remove();
                bodyEl.style.display = '';
            } );

            saveBtn.addEventListener( 'click', async () => {
                const content     = editable.innerHTML.trim();
                const plainCheck  = ( editable.textContent || '' ).trim();
                const hasMediaTag = /<(?:img|video|audio|iframe|embed)\b/i.test( content );
                if ( ! plainCheck && ! hasMediaTag ) {
                    jtInlineEditorEmpty( editable );
                    return;
                }

                saveBtn.disabled = true;
                saveBtn.textContent = state.i18n?.saving || 'Saving...';

                try {
                    // edit_token: the server refuses (409) if someone saved this reply
                    // after this page loaded, instead of overwriting their save.
                    const res = await window.jetonomyRest.restFetch( `/replies/${ replyId }`, {
                        method: 'PATCH',
                        body: { content, ...( trigger.dataset.editToken && { edit_token: trigger.dataset.editToken } ) },
                    } );

                    if ( res.ok ) {
                        // Reload so the display filter (wpautop) renders paragraphs.
                        window.location.reload();
                    } else {
                        const err = res.data || {};
                        if ( window.bnToast ) window.bnToast( err.message || state.i18n?.failedSave || 'Failed to save.' );
                        saveBtn.disabled = false;
                        saveBtn.textContent = state.i18n?.save || 'Save';
                    }
                } catch {
                    if ( window.bnToast ) window.bnToast( state.i18n?.networkError || 'Network error. Please try again.' );
                    saveBtn.disabled = false;
                    saveBtn.textContent = state.i18n?.save || 'Save';
                }
            } );
        },

        // ── Follow post ──
        //
        // Two-step subscription protocol: when unfollowing we GET the existing
        // subscription row to find its ID, then DELETE it. The follow path is
        // a single POST. We apply the optimistic UI flip in `apply` and let
        // the helper revert from snapshot if the mutating request fails.
        *followPost( event ) {
            const el = getElement();
            const btnEl = el.ref;
            const postId = btnEl.dataset.postId;
            const wasFollowing = btnEl.dataset.following === '1';
            if ( ! postId ) return;
            const busyKey = `post:${ postId }`;
            if ( jtFollowBusy.has( busyKey ) ) return;
            jtFollowBusy.add( busyKey );
            try {
                const applyFollowingUI = ( following ) => {
                    if ( following ) {
                        btnEl.dataset.following = '1';
                        btnEl.textContent = state.i18n?.following || 'Following';
                        btnEl.classList.remove( 'jt-btn-ghost' );
                        btnEl.classList.add( 'jt-btn-fill', 'jt-following' );
                    } else {
                        btnEl.dataset.following = '0';
                        btnEl.textContent = state.i18n?.follow || 'Follow';
                        btnEl.classList.remove( 'jt-btn-fill', 'jt-following' );
                        btnEl.classList.add( 'jt-btn-ghost' );
                    }
                };

                // Unfollow path needs the subscription ID before we can DELETE.
                // We resolve that BEFORE the optimistic helper runs so the
                // helper's `fetch` is a single, atomic request whose failure can
                // be cleanly reverted.
                let subscriptionId = null;
                if ( wasFollowing ) {
                    try {
                        const res = yield window.jetonomyRest.restFetch( `/subscriptions?object_type=post&object_id=${ postId }` );
                        if ( res.ok ) {
                            const data = res.data || {};
                            const subs = data.data || [];
                            if ( subs.length > 0 ) subscriptionId = subs[ 0 ].id;
                        }
                    } catch { /* fall through — DELETE will fail and revert */ }
                    if ( ! subscriptionId ) {
                        // Nothing to delete; UI already in correct state.
                        return;
                    }
                }

                yield window.jetonomyOptimistic.gen( {
                    apply: () => {
                        applyFollowingUI( ! wasFollowing );
                        return { wasFollowing };
                    },
                    fetch: () => wasFollowing
                        ? window.jetonomyRest.restFetch( `/subscriptions/${ subscriptionId }`, {
                            method: 'DELETE',
                        } )
                        : window.jetonomyRest.restFetch( `/subscriptions`, {
                            method: 'POST',
                            body: { object_type: 'post', object_id: parseInt( postId ), via: 'both' },
                        } ),
                    revert: ( snap ) => { applyFollowingUI( snap.wasFollowing ); },
                    toastOnError: true,
                    errorFallback: state.i18n?.failedSave || 'Failed to save.',
                } );
            } finally {
                jtFollowBusy.delete( busyKey );
            }
        },

        // ── Follow space ──
        *followSpace( event ) {
            const el = getElement();
            const btnEl = el.ref;
            const spaceId = btnEl.dataset.spaceId;
            const wasFollowing = btnEl.dataset.following === '1';
            if ( ! spaceId ) return;
            // Every follow button of this space (card and header) shares one in-flight slot, so the
            // "already unfollowed elsewhere" read below only runs when no write of ours is pending.
            const busyKey = `space:${ spaceId }`;
            if ( jtFollowBusy.has( busyKey ) ) return;
            jtFollowBusy.add( busyKey );
            try {
                // The space header's toggle carries a bell icon beside its text, so
                // write the label span when there is one instead of wiping the icon.
                const labelEl = btnEl.querySelector( '.jt-follow-label' ) || btnEl;
                const applyFollowingUI = ( following ) => {
                    // The name carries the state ("Follow Design" / "Following Design", or the visible
                    // word on the header button); no aria-pressed, which would say "Following, pressed".
                    // A grid card names its space ("Follow Design"); the header button has no such data.
                    const named = following ? btnEl.dataset.labelOn : btnEl.dataset.labelOff;
                    if ( named ) btnEl.setAttribute( 'aria-label', named );
                    if ( following ) {
                        btnEl.dataset.following = '1';
                        labelEl.textContent = state.i18n?.following || 'Following';
                        btnEl.classList.remove( 'jt-btn-ghost' );
                        btnEl.classList.add( 'jt-btn-fill', 'jt-following' );
                    } else {
                        btnEl.dataset.following = '0';
                        labelEl.textContent = state.i18n?.follow || 'Follow';
                        btnEl.classList.remove( 'jt-btn-fill', 'jt-following' );
                        btnEl.classList.add( 'jt-btn-ghost' );
                    }
                };

                let subscriptionId = null;
                if ( wasFollowing ) {
                    let gone = false;
                    try {
                        const res = yield window.jetonomyRest.restFetch( `/subscriptions?object_type=space&object_id=${ spaceId }` );
                        if ( res.ok ) {
                            const data = res.data || {};
                            const subs = data.data || [];
                            if ( subs.length > 0 ) subscriptionId = subs[ 0 ].id;
                            else gone = true;
                        }
                    } catch { /* fall through */ }
                    // No row of its own: unfollowed elsewhere (another tab), or followed only through its category.
                    if ( gone ) {
                        const sp = yield window.jetonomyRest.restFetch( `/spaces/${ spaceId }` );
                        if ( sp.ok && sp.data && sp.data.is_subscribed ) {
                            if ( window.bnToast ) window.bnToast( state.i18n?.followedViaCategory || 'You follow this through its category. Unfollow the category to stop.' );
                        } else {
                            applyFollowingUI( false );
                        }
                    }
                    if ( ! subscriptionId ) return;
                }

                yield window.jetonomyOptimistic.gen( {
                    apply: () => {
                        applyFollowingUI( ! wasFollowing );
                        return { wasFollowing };
                    },
                    fetch: () => wasFollowing
                        ? window.jetonomyRest.restFetch( `/subscriptions/${ subscriptionId }`, {
                            method: 'DELETE',
                        } )
                        : window.jetonomyRest.restFetch( `/subscriptions`, {
                            method: 'POST',
                            body: { object_type: 'space', object_id: parseInt( spaceId ), via: 'both' },
                        } ),
                    onSuccess: () => {
                        if ( window.bnToast ) {
                            window.bnToast( wasFollowing
                                ? ( state.i18n?.unfollowedSpace || 'Unfollowed space' )
                                : ( state.i18n?.followingSpace || 'Following space' )
                            );
                        }
                    },
                    revert: ( snap ) => { applyFollowingUI( snap.wasFollowing ); },
                    toastOnError: true,
                    errorFallback: state.i18n?.failedSave || 'Failed to save.',
                } );
            } finally {
                jtFollowBusy.delete( busyKey );
            }
        },

        // ── Follow category ──
        // One subscription row per category; its spaces (including ones added later) are derived
        // server-side, so unfollowing never touches a space the member follows directly.
        *followCategory() {
            const btnEl = getElement().ref;
            const catId = btnEl.dataset.categoryId;
            const wasFollowing = btnEl.dataset.following === '1';
            if ( ! catId ) return;
            const busyKey = `category:${ catId }`;
            if ( jtFollowBusy.has( busyKey ) ) return;
            jtFollowBusy.add( busyKey );
            try {
                const labelEl = btnEl.querySelector( '.jt-follow-label' ) || btnEl;
                const applyFollowingUI = ( following ) => {
                    const named = following ? btnEl.dataset.labelOn : btnEl.dataset.labelOff;
                    if ( named ) btnEl.setAttribute( 'aria-label', named );
                    btnEl.dataset.following = following ? '1' : '0';
                    labelEl.textContent = following ? ( state.i18n?.following || 'Following' ) : ( state.i18n?.follow || 'Follow' );
                    btnEl.classList.toggle( 'jt-btn-fill', following );
                    btnEl.classList.toggle( 'jt-following', following );
                    btnEl.classList.toggle( 'jt-btn-ghost', ! following );
                };

                let subscriptionId = null;
                if ( wasFollowing ) {
                    const res = yield window.jetonomyRest.restFetch( `/subscriptions?object_type=category&object_id=${ catId }` );
                    const subs = ( res.ok && res.data && res.data.data ) || [];
                    if ( subs.length > 0 ) subscriptionId = subs[ 0 ].id;
                    // Already unfollowed elsewhere (another tab): show the real state.
                    else if ( res.ok ) applyFollowingUI( false );
                    if ( ! subscriptionId ) return;
                }

                yield window.jetonomyOptimistic.gen( {
                    apply: () => {
                        applyFollowingUI( ! wasFollowing );
                        return { wasFollowing };
                    },
                    fetch: () => wasFollowing
                        ? window.jetonomyRest.restFetch( `/subscriptions/${ subscriptionId }`, { method: 'DELETE' } )
                        : window.jetonomyRest.restFetch( '/subscriptions', {
                            method: 'POST',
                            body: { object_type: 'category', object_id: parseInt( catId, 10 ), via: 'both' },
                        } ),
                    onSuccess: () => {
                        if ( window.bnToast ) {
                            window.bnToast( wasFollowing
                                ? ( state.i18n?.unfollowedCategory || 'Unfollowed' )
                                : ( state.i18n?.followingCategory || 'Following' )
                            );
                        }
                    },
                    revert: ( snap ) => { applyFollowingUI( snap.wasFollowing ); },
                    toastOnError: true,
                    errorFallback: state.i18n?.failedSave || 'Failed to save.',
                } );
            } finally {
                jtFollowBusy.delete( busyKey );
            }
        },

        // ── Leave space ──
        // The join flow had no matching exit, so a member could join a space
        // from the front end but had no way to leave it, even though
        // DELETE /spaces/{id}/members/{user_id} (self-removal) already exists.
        // Confirm, self-remove, then reload so the whole page — join button,
        // member count, and any membership gate — reflects the non-member state.
        *leaveSpace() {
            const el      = getElement();
            const btnEl   = el.ref;
            const spaceId = btnEl.dataset.spaceId;
            const userId  = btnEl.dataset.userId;
            if ( ! spaceId || ! userId ) return;

            // Name the space in the question, so the member knows exactly what
            // they are leaving (the button sits inside the "Joined" menu).
            const spaceTitle = btnEl.dataset.spaceTitle || '';
            const asked      = spaceTitle && state.i18n?.confirmLeaveNamed
                ? state.i18n.confirmLeaveNamed.replace( '%s', spaceTitle )
                : ( state.i18n?.confirmLeaveSpace || 'Leave this space?' );
            // Say how they get back in: an approval or invite-only space does
            // not let a former member simply rejoin.
            const rejoin     = state.i18n?.leaveRejoin || {};
            const after      = rejoin[ btnEl.dataset.joinPolicy ] || rejoin.open || '';
            const question   = after ? asked + ' ' + after : asked;
            const confirmed = yield jetonomyConfirm( question, {
                title: state.i18n?.leaveSpace || 'Leave space',
                confirmLabel: state.i18n?.leave || 'Leave',
                cancelLabel: state.i18n?.cancel || 'Cancel',
                danger: true,
            } );
            if ( ! confirmed ) return;

            btnEl.disabled = true;
            const res = yield window.jetonomyRest.restFetch(
                '/spaces/' + spaceId + '/members/' + userId,
                { method: 'DELETE' }
            );
            btnEl.disabled = false;

            // 200 = left; 404/410 = already not a member (multi-actor safe). All
            // mean "you are out", so reload to show the non-member view.
            if ( res.ok || 404 === res.status || 410 === res.status ) {
                window.location.reload();
                return;
            }

            if ( window.bnToast ) {
                window.bnToast( ( res.data && res.data.message ) || state.i18n?.leaveSpaceFailed || 'Could not leave. Please try again.' );
            }
        },

        // ── Share post ──
        //
        // The dropdown is appended to document.body with `position: fixed` and
        // viewport-computed coordinates, not inserted as a sibling of the share
        // button. A sibling with `position: absolute; bottom: 100%` anchors to the
        // nearest positioned ancestor (`.jt-post-foot`, the shared parent), which is
        // wider than the button and at the bottom of the post card, so for posts
        // near the viewport top the dropdown lands off-screen. Same approach as
        // `.jt-more-dropdown` (see the jetonomy.css `.jt-more-dropdown` comment).
        // Layout of `.jt-post-foot` cannot affect anchoring. Right-aligned to the
        // button's right edge, clamped to the viewport left edge so it never
        // overflows horizontally.
        sharePost() {
            const el = getElement();
            const url = el.ref.dataset.postUrl;
            const title = el.ref.dataset.postTitle;
            if ( ! url ) return;

            // Toggle: if a dropdown opened by this button is already on the
            // page, close it instead of opening a second one.
            // Each dropdown carries its own close (jtClose) so its listeners go with it.
            const close = ( n ) => ( n.jtClose ? n.jtClose() : n.remove() );
            const existing = document.querySelector( '.jt-share-dropdown[data-jt-owner="' + el.ref.id + '"]' );
            if ( existing ) { close( existing ); return; }
            // Also clear any stale dropdown from a previous button (e.g. the
            // user clicked a different post's share before closing the last).
            document.querySelectorAll( '.jt-share-dropdown' ).forEach( close );

            const dropdown = document.createElement( 'div' );
            dropdown.className = 'jt-share-dropdown';
            if ( ! el.ref.id ) {
                el.ref.id = 'jt-share-btn-' + Math.random().toString( 36 ).slice( 2, 9 );
            }
            dropdown.dataset.jtOwner = el.ref.id;

            const encodedUrl = encodeURIComponent( url );
            const encodedTitle = encodeURIComponent( title || '' );

            // Lucide SVG icons (MIT). Mirror the files at
            // assets/icons/{link,twitter-x,facebook,linkedin}.svg (bluesky has no file) so the PHP
            // side can render the same glyphs via jetonomy_echo_icon().
            // Paths use stroke="currentColor" so they inherit the dropdown
            // item's text color (default + hover).
            const LUCIDE = {
                link:     '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>',
                x:        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 4l16 16"/><path d="M20 4L4 20"/></svg>',
                facebook: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 2h-3a5 5 0 0 0-5 5v3H7v4h3v8h4v-8h3l1-4h-4V7a1 1 0 0 1 1-1h3z"/></svg>',
                linkedin: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 8a6 6 0 0 1 6 6v7h-4v-7a2 2 0 0 0-2-2 2 2 0 0 0-2 2v7h-4v-7a6 6 0 0 1 6-6z"/><rect width="4" height="12" x="2" y="9"/><circle cx="4" cy="4" r="2"/></svg>',
                bluesky:  '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" stroke="none"><path d="M12 10.8c-1.087-2.114-4.046-6.053-6.798-7.995C2.566.944 1.561 1.266.902 1.565.139 1.908 0 3.08 0 3.768c0 .69.378 5.65.624 6.479.815 2.736 3.713 3.66 6.383 3.364.136-.02.275-.039.415-.056-.138.022-.276.04-.415.056-3.912.58-7.387 2.005-2.83 7.078 5.013 5.19 6.87-1.113 7.823-4.308.953 3.195 2.05 9.271 7.733 4.308 4.267-4.308 1.172-6.498-2.74-7.078a8.741 8.741 0 0 1-.415-.056c.14.017.279.036.415.056 2.67.297 5.568-.628 6.383-3.364.246-.828.624-5.79.624-6.478 0-.69-.139-1.861-.902-2.206-.659-.298-1.664-.62-4.3 1.24C16.046 4.748 13.087 8.687 12 10.8Z"/></svg>',
            };

            // Copy-link handler. The clipboard mechanics (and the reason the
            // execCommand fallback still exists) live in jtCopyText; this only
            // decides how the outcome is surfaced on this particular surface.
            const copyLink = async () => {
                const ok = await jtCopyText( url );
                if ( ! window.bnToast ) return;
                window.bnToast(
                    ok
                        ? ( state.i18n?.linkCopied || 'Link copied' )
                        : ( state.i18n?.linkCopyFailed || 'Could not copy the link. Copy it from the address bar.' ),
                    ok ? undefined : 'error'
                );
            };

            // Network rows come from PHP (Jetonomy\share_networks(), filter
            // jetonomy_share_networks); the template carries {url} and {title}.
            const networks = ( state.shareNetworks || [] ).map( ( n ) => ( {
                label: n.label,
                icon: LUCIDE[ n.icon ] || LUCIDE.link,
                href: n.url.replace( '{url}', encodedUrl ).replace( '{title}', encodedTitle ),
            } ) );
            const items = [
                { label: state.i18n?.copyLink || 'Copy link', icon: LUCIDE.link, action: () => { copyLink(); cleanup(); } },
                ...networks,
            ];

            // Parse a trusted Lucide SVG string (static constants above) into
            // a real SVGElement node. DOMParser avoids any innerHTML
            // assignment, which keeps the security linter + reviewers happy.
            const parseSvg = ( svgString ) => {
                const doc = new DOMParser().parseFromString( svgString, 'image/svg+xml' );
                return doc.documentElement;
            };

            items.forEach( item => {
                const btn = document.createElement( 'button' );
                btn.className = 'jt-share-item';
                btn.type = 'button';

                const iconSlot = document.createElement( 'span' );
                iconSlot.className = 'jt-share-item-icon';
                iconSlot.appendChild( parseSvg( item.icon ) );
                btn.appendChild( iconSlot );

                const labelNode = document.createElement( 'span' );
                labelNode.className = 'jt-share-item-label';
                labelNode.textContent = item.label;
                btn.appendChild( labelNode );

                if ( item.href ) {
                    btn.addEventListener( 'click', () => { window.open( item.href, '_blank', 'width=600,height=400' ); cleanup(); } );
                } else if ( item.action ) {
                    btn.addEventListener( 'click', item.action );
                }
                dropdown.appendChild( btn );
            } );

            // Position using viewport coordinates — `fixed` so no ancestor
            // layout can displace us. Append to body so z-index stacking is
            // predictable (no accidental clipping by `overflow: hidden` in a
            // card). Apply `position: fixed` BEFORE insertion so the dropdown
            // shrinks to content width (display:block default would take full
            // body width and blow up offsetWidth).
            dropdown.style.position = 'fixed';
            dropdown.style.top = '-9999px';
            dropdown.style.left = '-9999px';
            document.body.appendChild( dropdown );
            const rect = el.ref.getBoundingClientRect();
            const dropWidth = dropdown.offsetWidth || 176;
            const dropHeight = dropdown.offsetHeight || 180;
            const gap = 4;
            let top = rect.bottom + gap;
            let left = rect.right - dropWidth;
            if ( left < 8 ) left = 8;                                        // clamp to left viewport edge
            if ( left + dropWidth > window.innerWidth - 8 ) {                 // clamp to right viewport edge
                left = window.innerWidth - dropWidth - 8;
            }
            // If there's not enough room below, flip above the button.
            if ( top + dropHeight > window.innerHeight - 8 && rect.top > dropHeight + gap + 8 ) {
                top = rect.top - dropHeight - gap;
            }
            dropdown.style.top = top + 'px';
            dropdown.style.left = left + 'px';

            // Close on scroll or resize. The dropdown uses position: fixed so
            // scrolling the page would otherwise let the dropdown visibly
            // detach from its post (reproduced: 200px scroll moves the button
            // up, dropdown stays in place, gap grows to 204px). Matching the
            // pattern on Twitter / Reddit / GitHub: dismiss on scroll rather
            // than reposition-tracking. Click-outside still applies.
            const cleanup = () => {
                el.ref.setAttribute( 'aria-expanded', 'false' );
                dropdown.remove();
                document.removeEventListener( 'click', closeHandler );
                document.removeEventListener( 'keydown', keyHandler );
                window.removeEventListener( 'scroll', scrollHandler, true );
                window.removeEventListener( 'resize', scrollHandler );
            };
            dropdown.jtClose = cleanup;
            // Escape closes and hands focus back to the Share button; arrows move between items.
            const keyHandler = ( e ) => {
                if ( 'Escape' === e.key ) {
                    cleanup();
                    el.ref.focus();
                } else if ( dropdown.contains( document.activeElement ) ) {
                    window.jetonomySmartDropdown.menuKeys( dropdown, e );
                }
            };
            const closeHandler = ( e ) => {
                if ( ! dropdown.contains( e.target ) && e.target !== el.ref && ! el.ref.contains( e.target ) ) {
                    cleanup();
                }
            };
            const scrollHandler = () => { cleanup(); };
            // Scroll + resize listeners attach immediately. Wrapping them in
            // setTimeout(0) (as the click handler is) introduced a race —
            // a fast post-click scroll (Playwright `scrollBy` immediately
            // after `click()`, or a flick on a long page) could fire before
            // the next event-loop tick and miss the listener entirely.
            // Detected by 1.4.0 Pro COMBO smoke (D.share-scroll-detach).
            window.addEventListener( 'scroll', scrollHandler, { passive: true, capture: true } );
            window.addEventListener( 'resize', scrollHandler, { passive: true } );
            document.addEventListener( 'keydown', keyHandler );
            el.ref.setAttribute( 'aria-expanded', 'true' );
            window.jetonomySmartDropdown.items( dropdown )[0]?.focus( { preventScroll: true } );
            // Click-outside is the only listener that needs the next-tick
            // defer — the click that opened the dropdown is still bubbling
            // when we register, and we don't want it to instantly trigger
            // close-on-outside-click.
            setTimeout( () => {
                document.addEventListener( 'click', closeHandler );
            }, 0 );
        },

        // ── Toggle bookmark ──
        *toggleBookmark( event ) {
            const el = getElement();
            const btnEl = el.ref;
            const postId = btnEl.dataset.postId;
            if ( ! postId ) return;

            // One place that moves the bookmarked state (data attribute, class, pressed state) for
            // the optimistic apply, the server reconcile and the revert. The name stays "Bookmark":
            // aria-pressed is the state, so a name that also flipped would read "Remove bookmark, pressed".
            const setBookmarked = ( on ) => {
                on = !! on;
                btnEl.dataset.bookmarked = on ? '1' : '0';
                btnEl.classList.toggle( 'bookmarked', on );
                btnEl.setAttribute( 'aria-pressed', on ? 'true' : 'false' );
            };

            yield window.jetonomyOptimistic.gen( {
                apply: () => {
                    const wasBookmarked = btnEl.dataset.bookmarked === '1';
                    setBookmarked( ! wasBookmarked );
                    return { wasBookmarked };
                },
                fetch: () => window.jetonomyRest.restFetch( `/bookmarks`, {
                    method: 'POST',
                    body: { post_id: parseInt( postId ) },
                } ),
                onSuccess: ( data ) => {
                    if ( ! data ) return;
                    // Reconcile with server canonical value.
                    setBookmarked( data.bookmarked );
                    if ( window.bnToast ) {
                        window.bnToast( data.bookmarked
                            ? ( state.i18n?.bookmarked || 'Bookmarked' )
                            : ( state.i18n?.bookmarkRemoved || 'Bookmark removed' )
                        );
                    }
                    // On the My Bookmarks page (context="list"), removing a
                    // bookmark should drop the card it no longer belongs to —
                    // otherwise an unbookmarked post lingers on the list of
                    // bookmarks, which reads as broken.
                    if ( ! data.bookmarked && 'list' === btnEl.dataset.bookmarkContext ) {
                        const card = btnEl.closest( '.jt-row' );
                        if ( card ) {
                            card.style.transition = 'opacity 200ms';
                            card.style.opacity = '0';
                            setTimeout( () => {
                                const list = card.parentNode;
                                card.remove();
                                // The last one gone: show the page's own empty state.
                                if ( list && ! list.querySelector( '.jt-row' ) ) {
                                    const empty = document.querySelector( '.jt-bookmarks-empty' );
                                    if ( empty ) {
                                        empty.hidden = false;
                                        list.remove();
                                    }
                                }
                            }, 220 );
                        }
                    }
                },
                revert: ( snap ) => {
                    setBookmarked( snap.wasBookmarked );
                },
                toastOnError: true,
                errorFallback: state.i18n?.failedSave || 'Failed to save.',
            } );
        },

        // ── Flag / report post ──
        *flagPost( event ) {
            const el = getElement();
            const postId = el.ref.dataset.postId;
            if ( ! postId ) return;

            // Short-circuit if the user already reported this post in the
            // current render. Saves them filling the reason form just to get
            // a server-side "already flagged" rejection.
            if ( '1' === el.ref.dataset.flagged ) {
                if ( window.bnToast ) window.bnToast( state.i18n?.alreadyReported || 'You already reported this.' );
                return;
            }

            const sent = yield jetonomyReport( state.i18n?.reportPrompt || 'Why are you reporting this post?', state.i18n, ( report ) => jtSubmitFlag( 'post', postId, report, state.i18n ) );
            if ( ! sent ) return; // Cancelled

            // Reflect "already reported" state inline so the next click
            // hits the short-circuit above without a page reload.
            el.ref.dataset.flagged = '1';
            el.ref.classList.add( 'is-flagged' );
            el.ref.title = state.i18n?.alreadyReported || 'You already reported this.';
            el.ref.setAttribute( 'aria-label', el.ref.title );
        },

        // ── Flag / report reply ──
        *flagReply( event ) {
            const trigger = triggerOf( event );
            if ( ! trigger ) return;
            const replyId = trigger.dataset.replyId;
            if ( ! replyId ) return;

            yield jetonomyReport( state.i18n?.reportReplyPrompt || 'Why are you reporting this reply?', state.i18n, ( report ) => jtSubmitFlag( 'reply', replyId, report, state.i18n ) );
        },

        // ── Message button for an in-page messenger (jetonomy_member_message_event) ──
        // Jetonomy only announces the request; the messenger opens the conversation.
        openMessenger() {
            const el = getElement();
            const userId = parseInt( el.ref.dataset.userId, 10 );
            if ( ! el.ref.dataset.messageEvent || ! userId ) return;
            document.dispatchEvent( new CustomEvent( el.ref.dataset.messageEvent, { detail: { userId } } ) );
        },

        // ── Flag / report user ──
        *flagUser( event ) {
            const el = getElement();
            const userId = el.ref.dataset.userId;
            if ( ! userId ) return;

            yield jetonomyReport( state.i18n?.reportUserPrompt || 'Why are you reporting this user?', state.i18n, ( report ) => jtSubmitFlag( 'user', userId, report, state.i18n ) );
        },

        // ── Toggle "more" dropdown menu ──
        //
        // Uses jetonomySmartDropdown: a panel absolutely positioned inside the
        // reply card gets clipped by overflow (the last-reply More menu). The
        // shared primitive uses `position: fixed`, flips up
        // when there is no room below, and shifts to stay inside the
        // viewport. `group: 'jt-more'` ensures opening one closes the prior.
        toggleMoreMenu( event ) {
            event.stopPropagation();
            const trigger = triggerOf( event );
            if ( ! trigger ) return;
            const menu = trigger.closest( '.jt-more-menu' );
            if ( ! menu ) return;
            const panel = menu.querySelector( '.jt-more-dropdown' );
            if ( ! panel ) return;


            if ( ! trigger._jtDropdown ) {
                trigger._jtDropdown = window.jetonomySmartDropdown( trigger, panel, {
                    placement: 'bottom-end',
                    group: 'jt-more',
                    closeOnOutside: true,
                    closeOnEscape: true,
                } );
                // Initial state must be closed — primitive starts collapsed.
                panel.style.display = 'none';
            }
            trigger._jtDropdown.toggle();
        },

        // ── Inline post (topic) edit ──
        editPost( event ) {
            const el = getElement();
            const postId = el.ref.dataset.postId;
            const editToken = el.ref.dataset.editToken || '';
            if ( ! postId ) return;

            const article = el.ref.closest( 'article' ) || el.ref.closest( '.jt-post' );
            if ( ! article ) return;
            if ( article.querySelector( '.jt-post-editor' ) ) return;

            const bodyEl = article.querySelector( '.jt-post-body' );
            if ( ! bodyEl ) return;

            // The editor is a contenteditable <div> seeded with bodyEl.innerHTML, not a
            // <textarea> seeded with innerText, which strips <img> tags and all HTML and
            // would silently drop uploaded images from every edited post. The server
            // already kses'd this markup before we rendered it, so re-using it as
            // editor source is safe. On save we send editor.innerHTML so images,
            // links, and inline formatting round-trip intact. Text-only edits still
            // work - the user just types and the image stays visible in place.
            bodyEl.style.display = 'none';

            // Pro custom-fields renders a hidden, pre-filled editable block
            // ([data-jt-post-edit-fields]) after the body, plus a read-only
            // display block (.jt-custom-fields--display). Reveal the editable
            // block inside the editor so additional fields can be changed, and
            // hide the read-only copy while editing. Remember the block's home
            // so Cancel can put it back exactly where it was.
            const fieldsBlock = article.querySelector( '[data-jt-post-edit-fields]' );
            const displayBlock = article.querySelector( '.jt-custom-fields--display' );
            const fieldsHome = fieldsBlock ? fieldsBlock.parentNode : null;
            const fieldsNext = fieldsBlock ? fieldsBlock.nextSibling : null;

            const editor = document.createElement( 'div' );
            editor.className = 'jt-post-editor';
            editor.style.cssText = 'margin:8px 0';

            const editable = document.createElement( 'div' );
            editable.className = 'jt-editor-body jt-post-editor-body';
            editable.contentEditable = 'true';
            editable.setAttribute( 'role', 'textbox' );
            editable.setAttribute( 'aria-multiline', 'true' );
            editable.setAttribute( 'aria-label', state.i18n?.editPost || 'Edit post' );
            // Preserve the original HTML (including any <img>, <a>, <strong>,
            // etc.). This is the whole fix — innerHTML instead of innerText.
            editable.innerHTML = bodyEl.innerHTML.trim();

            const btnRow = document.createElement( 'div' );
            btnRow.style.cssText = 'display:flex;gap:8px;justify-content:flex-end;margin-top:8px';

            const cancelBtn = document.createElement( 'button' );
            cancelBtn.className = 'jt-btn jt-btn-ghost';
            cancelBtn.textContent = state.i18n?.cancel || 'Cancel';
            cancelBtn.type = 'button';

            const saveBtn = document.createElement( 'button' );
            saveBtn.className = 'jt-btn jt-btn-fill';
            saveBtn.textContent = state.i18n?.save || 'Save';
            saveBtn.type = 'button';

            btnRow.append( cancelBtn, saveBtn );
            editor.append( jtWithEditorToolbar( editable ) );
            if ( fieldsBlock ) {
                fieldsBlock.hidden = false;
                editor.append( fieldsBlock );
                if ( displayBlock ) displayBlock.style.display = 'none';
            }
            editor.append( btnRow );
            bodyEl.after( editor );
            // Move caret to end of existing content so the user can continue
            // typing without losing position — UX parity with textarea focus.
            editable.focus();
            const range = document.createRange();
            range.selectNodeContents( editable );
            range.collapse( false );
            const sel = window.getSelection();
            sel.removeAllRanges();
            sel.addRange( range );

            cancelBtn.addEventListener( 'click', () => {
                // Put the editable fields block back where Pro rendered it and
                // re-hide it; restore the read-only display copy.
                if ( fieldsBlock && fieldsHome ) {
                    fieldsBlock.hidden = true;
                    fieldsHome.insertBefore( fieldsBlock, fieldsNext );
                }
                if ( displayBlock ) displayBlock.style.display = '';
                editor.remove();
                bodyEl.style.display = '';
            } );

            saveBtn.addEventListener( 'click', async () => {
                // Use innerHTML for the payload — the server wp_kses_post's
                // it on receive so anything disallowed is stripped there.
                // Validate with textContent so an "all whitespace / empty
                // tags" editor doesn't trip us into submitting nothing.
                const content     = editable.innerHTML.trim();
                const plainCheck  = ( editable.textContent || '' ).trim();
                const hasMediaTag = /<(?:img|video|audio|iframe|embed)\b/i.test( content );
                if ( ! plainCheck && ! hasMediaTag ) {
                    jtInlineEditorEmpty( editable );
                    return;
                }

                saveBtn.disabled = true;
                saveBtn.textContent = state.i18n?.saving || 'Saving...';

                // Collect Pro custom-field inputs from the revealed edit block via
                // the shared collector (window.jetonomyCollectCustomFields). Omitted
                // entirely when the extension is off (no block, no inputs).
                // edit_token: the server refuses (409) if someone saved this topic
                // after this page loaded, instead of overwriting their save.
                const body = { content, ...( editToken && { edit_token: editToken } ) };
                if ( fieldsBlock && window.jetonomyCollectCustomFields ) {
                    const customFields = window.jetonomyCollectCustomFields( fieldsBlock );
                    if ( Object.keys( customFields ).length > 0 ) {
                        body.custom_fields = customFields;
                    }
                }

                try {
                    const res = await window.jetonomyRest.restFetch( `/posts/${ postId }`, {
                        method: 'PATCH',
                        body,
                    } );

                    if ( res.ok ) {
                        window.location.reload();
                    } else {
                        const err = res.data || {};
                        if ( window.bnToast ) window.bnToast( err.message || state.i18n?.failedSave || 'Failed to save.' );
                        saveBtn.disabled = false;
                        saveBtn.textContent = state.i18n?.save || 'Save';
                    }
                } catch {
                    if ( window.bnToast ) window.bnToast( state.i18n?.networkError || 'Network error. Please try again.' );
                    saveBtn.disabled = false;
                    saveBtn.textContent = state.i18n?.save || 'Save';
                }
            } );
        },

        // ── Pin / Unpin post ──
        //
        // Pin/unpin reloads the page on success (the sticky position affects
        // the surrounding listing, not just one card), so the optimistic
        // "snapshot" is just a token; the real revert path is when the server
        // returns non-OK — the helper toasts and we stay on the page.
        *pinPost( event ) {
            const el = getElement();
            const postId = el.ref.dataset.postId;
            if ( ! postId ) return;

            yield window.jetonomyOptimistic.gen( {
                apply: () => null,
                // Send the state the button showed, so a stale tab cannot undo
                // another moderator's pin.
                fetch: () => window.jetonomyRest.restFetch( `/posts/${ postId }/pin`, {
                    method: 'POST',
                    body: { pinned: el.ref.dataset.pin === '1' },
                } ),
                onSuccess: ( data ) => {
                    if ( window.bnToast ) {
                        window.bnToast( data && data.is_sticky
                            ? ( state.i18n?.postPinned || 'Pinned to this space' )
                            : ( state.i18n?.postUnpinned || 'Unpinned from this space' )
                        );
                    }
                    setTimeout( () => window.location.reload(), 600 );
                },
                revert: () => { /* No optimistic UI to undo — helper will toast. */ },
                toastOnError: true,
                errorFallback: state.i18n?.failedPin || 'Failed to toggle pin.',
            } );
        },

        // ── Close / reopen topic (moderators) ──
        // POSTs to /posts/:id/close with the state the button showed (a stale
        // tab must not reopen a topic another moderator just closed). We
        // reload on success because closing/reopening flips the composer guard
        // and the closed banner — let the page re-render rather than mirror that
        // state across the whole post view.
        *toggleClose( event ) {
            const el = getElement();
            const postId = el.ref.dataset.postId;
            if ( ! postId ) return;

            yield window.jetonomyOptimistic.gen( {
                apply: () => null,
                fetch: () => window.jetonomyRest.restFetch( `/posts/${ postId }/close`, {
                    method: 'POST',
                    body: { closed: el.ref.dataset.close === '1' },
                } ),
                onSuccess: ( data ) => {
                    if ( window.bnToast ) {
                        window.bnToast( data && data.is_closed
                            ? ( state.i18n?.topicClosed || 'Topic closed' )
                            : ( state.i18n?.topicReopened || 'Topic reopened' )
                        );
                    }
                    setTimeout( () => window.location.reload(), 600 );
                },
                revert: () => { /* No optimistic UI to undo — helper will toast. */ },
                toastOnError: true,
                errorFallback: state.i18n?.failedClose || 'Failed to update topic.',
            } );
        },
        // ── Toggle private visibility ──
        *togglePrivate( event ) {
            const el = getElement();
            const postId = el.ref.dataset.postId;
            const isPrivate = el.ref.dataset.private === '1';
            if ( ! postId ) return;

            try {
                const res = yield window.jetonomyRest.restFetch( `/posts/${ postId }`, {
                    method: 'PATCH',
                    body: { is_private: ! isPrivate },
                } );

                if ( res.ok ) {
                    const data = res.data || {};
                    if ( window.bnToast ) {
                        window.bnToast( data.is_private ? ( state.i18n?.madePrivate || 'Topic is now private' ) : ( state.i18n?.madePublic || 'Topic is now public' ) );
                    }
                    setTimeout( () => window.location.reload(), 600 );
                } else {
                    const err = res.data || {};
                    if ( window.bnToast ) {
                        window.bnToast( err.message || state.i18n?.failedTogglePrivate || 'Failed to change visibility.' );
                    }
                }
            } catch {
                if ( window.bnToast ) {
                    window.bnToast( state.i18n?.networkError || 'Network error. Please try again.' );
                }
            }
        },
        // ── Move post (topic) to another space ──
        *movePost( event ) {
            const el = getElement();
            const postId = el.ref.dataset.postId;
            const currentSpaceId = el.ref.dataset.spaceId;
            if ( ! postId ) return;

            const spaceId = yield jetonomySpacePicker(
                state.i18n?.moveTopicTitle || 'Move topic to another space',
                currentSpaceId
            );
            if ( ! spaceId ) return;

            try {
                const res = yield window.jetonomyRest.restFetch( `/posts/${ postId }/move`, {
                    method: 'POST',
                    body: { target_space_id: parseInt( spaceId, 10 ) },
                } );

                if ( res.ok ) {
                    const data = res.data || {};
                    if ( window.bnToast ) {
                        window.bnToast( state.i18n?.topicMoved || 'Topic moved successfully.' );
                    }
                    const base = state.communityBase || '/community';
                    setTimeout( () => {
                        window.location.href = `${ base }/s/${ data.space_slug }/t/${ data.slug }/`;
                    }, 600 );
                } else {
                    const err = res.data || {};
                    if ( window.bnToast ) {
                        window.bnToast( err.message || state.i18n?.moveFailed || 'Failed to move topic.' );
                    }
                }
            } catch {
                if ( window.bnToast ) {
                    window.bnToast( state.i18n?.networkError || 'Network error. Please try again.' );
                }
            }
        },

        // ── Merge post (topic) into another ──
        *mergePost( event ) {
            const trigger = triggerOf( event );
            if ( ! trigger ) return;
            const postId = trigger.dataset.postId;
            const spaceId = trigger.dataset.spaceId;
            if ( ! postId ) return;

            // Resolve the source topic title once so the picker can show a
            // "From: <title>" anchor — the moderator never has to scroll up
            // mid-search to remember what they were merging.
            const article    = trigger.closest( 'article' ) || trigger.closest( '.jt-post' );
            const titleEl    = article && ( article.querySelector( '.jt-post-title' ) || article.querySelector( 'h1' ) );
            const sourceTitle = titleEl ? titleEl.textContent.trim() : '';

            // Prompt for target post ID via search
            const targetId = yield jetonomyPostPicker( state.i18n?.mergeTopicTitle || 'Merge into another topic', postId, spaceId, sourceTitle );
            if ( ! targetId ) return;

            if ( ! ( yield jetonomyConfirm( state.i18n?.confirmMerge || 'Merge this topic into the selected one? Its post, replies, votes and followers move there and this topic goes to the trash.', { danger: true } ) ) ) return;

            try {
                const res = yield window.jetonomyRest.restFetch( `/posts/${ postId }/merge`, {
                    method: 'POST',
                    body: { target_post_id: parseInt( targetId, 10 ) },
                } );

                if ( res.ok ) {
                    const data = res.data || {};
                    if ( window.bnToast ) {
                        window.bnToast( state.i18n?.topicMerged || 'Topics merged successfully.' );
                    }
                    const base = state.communityBase || '/community';
                    setTimeout( () => {
                        window.location.href = `${ base }/s/${ data.space_slug }/t/${ data.slug }/`;
                    }, 600 );
                } else {
                    const err = res.data || {};
                    if ( window.bnToast ) {
                        window.bnToast( err.message || state.i18n?.mergeFailed || 'Failed to merge topics.' );
                    }
                }
            } catch {
                if ( window.bnToast ) {
                    window.bnToast( state.i18n?.networkError || 'Network error. Please try again.' );
                }
            }
        },

        // ── Split reply to new topic ──
        *splitReply( event ) {
            const trigger = triggerOf( event );
            if ( ! trigger ) return;
            const replyId = trigger.dataset.replyId;
            const spaceId = trigger.dataset.spaceId;
            if ( ! replyId ) return;

            const title = yield jetonomyPrompt( state.i18n?.splitReplyTitle || 'Enter a title for the new topic:', '' );
            if ( ! title ) return;

            try {
                const body = { title };
                if ( spaceId ) {
                    body.space_id = parseInt( spaceId, 10 );
                }

                const res = yield window.jetonomyRest.restFetch( `/replies/${ replyId }/split`, {
                    method: 'POST',
                    body,
                } );

                if ( res.ok ) {
                    const data = res.data || {};
                    if ( window.bnToast ) {
                        window.bnToast( state.i18n?.replySplit || 'Reply split into new topic.' );
                    }
                    const base = state.communityBase || '/community';
                    setTimeout( () => {
                        window.location.href = `${ base }/s/${ data.space_slug }/t/${ data.slug }/`;
                    }, 600 );
                } else {
                    const err = res.data || {};
                    if ( window.bnToast ) {
                        window.bnToast( err.message || state.i18n?.splitFailed || 'Failed to split reply.' );
                    }
                }
            } catch {
                if ( window.bnToast ) {
                    window.bnToast( state.i18n?.networkError || 'Network error. Please try again.' );
                }
            }
        },

        // ── Delete post (topic) ──
        *deletePost( event ) {
            const el = getElement();
            const postId = el.ref.dataset.postId;
            const spaceSlug = el.ref.dataset.spaceSlug;
            if ( ! postId ) return;

            if ( ! ( yield jetonomyConfirm( state.i18n?.confirmDeletePost || 'Are you sure you want to delete this topic?', { danger: true } ) ) ) return;

            try {
                const res = yield window.jetonomyRest.restFetch( `/posts/${ postId }`, {
                    method: 'DELETE',
                } );

                if ( res.ok ) {
                    // Redirect to space listing
                    const base = state.communityBase || '/community';
                    window.location.href = spaceSlug ? `${ base }/s/${ spaceSlug }/` : `${ base }/`;
                } else {
                    const err = res.data || {};
                    if ( window.bnToast ) window.bnToast( err.message || state.i18n?.failedDelete || 'Failed to delete.' );
                }
            } catch {
                if ( window.bnToast ) window.bnToast( state.i18n?.networkError || 'Network error. Please try again.' );
            }
        },

        // ── Restore / delete permanently a trashed topic (moderators) ──
        // The route, method, confirm text and redirect all come from the
        // button, so Restore (POST space-scoped approve) and Delete
        // permanently (DELETE /posts/{id}?force=true) share one action.
        *trashedPostAction() {
            const btn = getElement().ref;
            const path = btn.getAttribute( 'data-rest-path' );
            if ( ! path ) return;

            if ( ! ( yield confirmButton( btn, { danger: true } ) ) ) return;

            btn.disabled = true;
            try {
                const res = yield window.jetonomyRest.restFetch( path, {
                    method: btn.getAttribute( 'data-rest-method' ) || 'POST',
                } );
                if ( res.ok ) {
                    const redirect = btn.getAttribute( 'data-redirect' );
                    if ( redirect ) {
                        window.location.assign( redirect );
                    } else {
                        window.location.reload();
                    }
                    return;
                }
                btn.disabled = false;
                if ( window.bnToast ) window.bnToast( ( res.data && res.data.message ) || state.i18n?.failedDelete || 'Failed to delete.' );
            } catch {
                btn.disabled = false;
                if ( window.bnToast ) window.bnToast( state.i18n?.networkError || 'Network error. Please try again.' );
            }
        },

        // ── Delete reply ──
        *deleteReply( event ) {
            const trigger = triggerOf( event );
            if ( ! trigger ) return;
            const replyId = trigger.dataset.replyId;
            if ( ! replyId ) return;

            if ( ! ( yield jetonomyConfirm( state.i18n?.confirmDeleteReply || 'Are you sure you want to delete this reply?', { danger: true } ) ) ) return;

            try {
                const res = yield window.jetonomyRest.restFetch( `/replies/${ replyId }`, {
                    method: 'DELETE',
                } );

                if ( res.ok ) {
                    const replyEl = trigger.closest( '.jt-reply' );
                    if ( replyEl ) {
                        replyEl.style.opacity = '0.3';
                        replyEl.style.pointerEvents = 'none';
                        setTimeout( () => replyEl.remove(), 300 );
                    }
                } else {
                    const err = res.data || {};
                    if ( window.bnToast ) window.bnToast( err.message || state.i18n?.failedDelete || 'Failed to delete.' );
                }
            } catch {
                if ( window.bnToast ) window.bnToast( state.i18n?.networkError || 'Network error. Please try again.' );
            }
        },

        // ── Unblock a user (from a blocked-author tombstone) ──
        //
        // DELETE /users/me/blocks/:id, then reload so every tombstone for
        // that author across the page (and the read-surface SQL filters on
        // the next request) reflect the unblock immediately.
        *unblockUser( event ) {
            const trigger = triggerOf( event );
            if ( ! trigger ) return;
            const userId = trigger.dataset.userId;
            if ( ! userId ) return;

            trigger.disabled = true;

            try {
                const res = yield window.jetonomyRest.restFetch( `/users/me/blocks/${ userId }`, {
                    method: 'DELETE',
                } );

                if ( res.ok ) {
                    window.location.reload();
                } else {
                    const err = res.data || {};
                    if ( window.bnToast ) window.bnToast( err.message || state.i18n?.failedSave || 'Failed to save.' );
                    trigger.disabled = false;
                }
            } catch {
                if ( window.bnToast ) window.bnToast( state.i18n?.networkError || 'Network error. Please try again.' );
                trigger.disabled = false;
            }
        },

        // ── Block a user (profile ⋯ menu) ──
        //
        // POST /users/me/blocks after a confirm whose wording the server
        // rendered (translated), then reload so the profile shows the blocked
        // state and every read surface applies it.
        *blockMember( event ) {
            const trigger = triggerOf( event );
            if ( ! trigger?.dataset.userId ) return;

            const ok = yield jetonomyConfirm( trigger.dataset.confirm, {
                title: trigger.dataset.confirmTitle,
                confirmLabel: trigger.dataset.confirmLabel,
                danger: true,
            } );
            if ( ! ok ) return;

            trigger.disabled = true;
            try {
                const res = yield window.jetonomyRest.restFetch( '/users/me/blocks', {
                    method: 'POST',
                    body: { user_id: parseInt( trigger.dataset.userId, 10 ) },
                } );
                if ( res.ok ) {
                    window.location.reload();
                    return;
                }
                if ( window.bnToast ) window.bnToast( res.data?.message || state.i18n?.failedSave || 'Failed to save.' );
            } catch {
                if ( window.bnToast ) window.bnToast( state.i18n?.networkError || 'Network error. Please try again.' );
            }
            trigger.disabled = false;
        },

        // ── Accept reply as best answer (Q&A) ──
        //
        // Server-side mutation reloads the page on success because the
        // "accepted" badge moves to the new reply and the previously-accepted
        // reply needs to lose its mark — we let the page rerender handle that
        // rather than mirror cross-card state here.
        *acceptReply( event ) {
            const el = getElement();
            const replyId = el.ref.dataset.replyId;
            if ( ! replyId ) return;

            yield window.jetonomyOptimistic.gen( {
                apply: () => null,
                fetch: () => window.jetonomyRest.restFetch( `/replies/${ replyId }/accept`, {
                    method: 'POST',
                } ),
                onSuccess: () => {
                    if ( window.bnToast ) window.bnToast( state.i18n?.accepted || 'Accepted' );
                    setTimeout( () => window.location.reload(), 600 );
                },
                revert: () => { /* No optimistic UI — helper toasts on error. */ },
                toastOnError: true,
                errorFallback: state.i18n?.failedSave || 'Failed to save.',
            } );
        },

        // ── Un-accept reply (author / moderator) ──
        // DELETE /replies/:id/accept clears the accepted answer. Reload so the
        // "ACCEPTED ANSWER" callout, the green border, and the Accept buttons on
        // the other replies all return to the unresolved state.
        *unacceptReply( event ) {
            const el = getElement();
            const replyId = el.ref.dataset.replyId;
            if ( ! replyId ) return;

            yield window.jetonomyOptimistic.gen( {
                apply: () => null,
                fetch: () => window.jetonomyRest.restFetch( `/replies/${ replyId }/accept`, {
                    method: 'DELETE',
                } ),
                onSuccess: () => {
                    if ( window.bnToast ) window.bnToast( state.i18n?.unaccepted || 'Marked as unanswered' );
                    setTimeout( () => window.location.reload(), 600 );
                },
                revert: () => { /* No optimistic UI — helper toasts on error. */ },
                toastOnError: true,
                errorFallback: state.i18n?.failedSave || 'Failed to save.',
            } );
        },

        // ── Set roadmap status on an idea (moderator only, Ideas spaces) ──
        *setIdeaStatus( event ) {
            const ctx = getContext();
            const postId = ctx.postId;
            const btn = event.currentTarget || event.target;
            const newStatus = btn?.dataset?.status;
            if ( ! postId || ! newStatus ) return;
            if ( btn?.classList?.contains( 'is-active' ) ) return; // no-op

            const setter = btn.closest( '.jt-idea-status-setter' );
            const allBtns = setter ? setter.querySelectorAll( '.jt-idea-status-btn' ) : [];

            yield window.jetonomyOptimistic.gen( {
                apply: () => {
                    // Optimistic active swap so the picker reacts instantly.
                    const prevActive = setter?.querySelector( '.jt-idea-status-btn.is-active' ) || null;
                    allBtns.forEach( ( b ) => {
                        b.classList.remove( 'is-active' );
                        b.setAttribute( 'aria-pressed', 'false' );
                    } );
                    btn.classList.add( 'is-active' );
                    btn.setAttribute( 'aria-pressed', 'true' );
                    allBtns.forEach( ( b ) => { b.disabled = true; } );
                    return { prevActive };
                },
                fetch: () => window.jetonomyRest.restFetch( `/posts/${ postId }/idea-status`, {
                    method: 'POST',
                    body: { idea_status: newStatus },
                } ),
                onSuccess: () => {
                    // Mirror the change to the post-header pill so the read-
                    // only badge customers see at the top stays in sync with
                    // the picker below.
                    const pill = document.querySelector( '.jt-post-head .jt-idea-pill:not(.jt-idea-status-btn)' );
                    if ( pill ) {
                        pill.className = 'jt-idea-pill jt-idea-pill-' + newStatus;
                        pill.textContent = btn.textContent.trim();
                    }
                    if ( window.bnToast ) window.bnToast( state.i18n?.statusUpdated || 'Roadmap status updated' );
                },
                revert: ( snap ) => {
                    allBtns.forEach( ( b ) => {
                        b.classList.remove( 'is-active' );
                        b.setAttribute( 'aria-pressed', 'false' );
                    } );
                    if ( snap.prevActive ) {
                        snap.prevActive.classList.add( 'is-active' );
                        snap.prevActive.setAttribute( 'aria-pressed', 'true' );
                    }
                },
                onFinally: () => {
                    allBtns.forEach( ( b ) => { b.disabled = false; } );
                },
                toastOnError: true,
                errorFallback: state.i18n?.failedSave || 'Failed to save.',
            } );
        },

        // ── Sub-category chip: show / hide its spaces (one open at a time) ──
        toggleSub() {
            const ctx = getContext();
            ctx.openSub = ctx.openSub === ctx.subId ? 0 : ctx.subId;
        },

        // ── Toggle collapsible thread ──
        toggleThread() {
            const ctx = getContext();
            ctx.collapsed = ! ctx.collapsed;
        },

        // ── Composer ──
        cancelReplyComposer() {
            state.composerReplyTo = null;
            state.replyToId = null;
            state.replyToAuthor = '';

            // Remove the reply-to indicator.
            const composer = document.getElementById( 'jt-composer' );
            if ( composer ) {
                const existing = composer.querySelector( '.jt-replying-to' );
                if ( existing ) existing.remove();
            }
        },

        // ── Set reply-to parent (threaded replies) ──
        setReplyTo( event ) {
            const trigger = triggerOf( event );
            if ( ! trigger ) return;
            const replyId = trigger.dataset.replyId;
            const authorName = trigger.dataset.replyAuthor;
            state.replyToId = replyId ? parseInt( replyId, 10 ) : null;
            state.replyToAuthor = authorName || '';
            state.composerReplyTo = replyId || null;

            // Show "Replying to X" indicator in composer.
            const composer = document.getElementById( 'jt-composer' );
            if ( composer ) {
                // Remove existing indicator.
                const existing = composer.querySelector( '.jt-replying-to' );
                if ( existing ) existing.remove();

                if ( replyId ) {
                    const indicator = document.createElement( 'div' );
                    indicator.className = 'jt-replying-to';

                    // The sentence is translated whole ("Replying to %s") so languages can
                    // put the name where their grammar needs it.
                    const [ before, after = '' ] = ( state.i18n?.replyingTo || 'Replying to %s' ).split( '%s' );
                    const textNode = document.createTextNode( before );
                    const afterNode = document.createTextNode( after );
                    const strong = document.createElement( 'strong' );
                    strong.textContent = authorName || ( state.i18n?.thisMember || 'this member' );
                    const cancelBtn = document.createElement( 'button' );
                    cancelBtn.className = 'jt-replying-to-cancel';
                    cancelBtn.setAttribute( 'aria-label', state.i18n?.cancelReply || 'Cancel reply' );
                    cancelBtn.textContent = '\u2715';
                    cancelBtn.addEventListener( 'click', () => {
                        indicator.remove();
                        state.replyToId = null;
                        state.replyToAuthor = '';
                        state.composerReplyTo = null;
                    } );

                    indicator.appendChild( textNode );
                    indicator.appendChild( strong );
                    indicator.appendChild( afterNode );

                    // Quote the start of the reply being answered, so members
                    // with several replies from one author know which one this is.
                    const body    = document.querySelector( '#reply-' + replyId + ' .jt-reply-body' );
                    const excerpt = body ? body.textContent.replace( /\s+/g, ' ' ).trim() : '';
                    if ( excerpt ) {
                        const quote = document.createElement( 'a' );
                        quote.className = 'jt-replying-to-excerpt';
                        quote.dir = 'auto';
                        quote.href = '#reply-' + replyId;
                        quote.textContent = '\u201C' + ( excerpt.length > 80 ? excerpt.slice( 0, 80 ).trim() + '\u2026' : excerpt ) + '\u201D';
                        indicator.appendChild( quote );
                    }

                    indicator.appendChild( cancelBtn );
                    composer.prepend( indicator );
                }

                const input = composer.querySelector( '[contenteditable]' );
                if ( input ) {
                    input.focus();
                    composer.scrollIntoView( { behavior: 'smooth', block: 'center' } );
                }
            }
        },

        // ── Quote reply into composer ──
        quoteReply( event ) {
            const trigger = triggerOf( event );
            if ( ! trigger ) return;
            const replyId = trigger.dataset.replyId;
            const authorName = trigger.dataset.replyAuthor || 'Someone';

            // Find the reply body text.
            const replyEl = trigger.closest( '.jt-reply' );
            if ( ! replyEl ) return;
            // A private reply is never quoted: the quote would be public.
            if ( replyEl.querySelector( ':scope > .jt-reply-head .jt-private-tag' ) ) return;
            const bodyEl = replyEl.querySelector( '.jt-reply-body' );
            if ( ! bodyEl ) return;

            // Build the blockquote: the reply's paragraphs, lists and code,
            // trimmed to ~300 characters of text. dir="auto" lets a quote in
            // another script take its own direction (and its bar's side). The
            // cite carries its own dir so that resolution skips the (often
            // Latin) author name and reads the quoted text.
            const cite = document.createElement( 'cite' );
            cite.dir = 'auto';
            cite.textContent = authorName;
            const blockquote = document.createElement( 'blockquote' );
            blockquote.className = 'jt-quote';
            blockquote.dir = 'auto';
            blockquote.appendChild( cite );
            quoteCopy( bodyEl, blockquote, { left: 300 } );

            // Insert into composer.
            const composer = document.getElementById( 'jt-composer' );
            if ( ! composer ) return;
            const input = composer.querySelector( '[contenteditable]' );
            if ( ! input ) return;

            // Prepend the blockquote + a blank line for the user's reply.
            input.focus();
            input.insertBefore( blockquote, input.firstChild );
            const br = document.createElement( 'br' );
            if ( blockquote.nextSibling ) {
                input.insertBefore( br, blockquote.nextSibling );
            } else {
                input.appendChild( br );
            }

            // Also set reply-to parent for threading.
            state.replyToId = replyId ? parseInt( replyId, 10 ) : null;
            state.replyToAuthor = authorName;
            state.composerReplyTo = replyId || null;

            composer.scrollIntoView( { behavior: 'smooth', block: 'center' } );

            // Place cursor after the blockquote.
            const sel = window.getSelection();
            const range = document.createRange();
            range.setStartAfter( br );
            range.collapse( true );
            sel.removeAllRanges();
            sel.addRange( range );
        },

        // ── Editor input tracking ──
        onEditorInput() {
            // Typing clears the "write something first" error.
            const ctx = getContext();
            if ( ctx?.error ) {
                ctx.error = '';
            }
        },

        // ── Moderation: resolve a queued flag ──
        // Declarative replacement for the former classic moderation.js, used by
        // templates/partials/moderation/flag-card.php on the space queue. The card
        // carries an absolute data-resolve-endpoint prefix (so per-space queues
        // work); restFetch is path-based (owns restBase), so we trim restBase back
        // to a path. Status enum is the canonical server vocabulary: valid |
        // dismissed. (Replaces the dead dismissFlag action + moderation.js.)
        *resolveFlag() {
            const btn  = getElement().ref;
            const card = btn.closest( '.jt-mod-flag' );
            if ( ! card ) return;
            const flagId     = btn.getAttribute( 'data-flag-id' );
            const resolution = btn.getAttribute( 'data-resolution' );
            const endpoint   = card.getAttribute( 'data-resolve-endpoint' );
            if ( ! flagId || ! resolution || ! endpoint ) return;

            // Remove trashes the content, so its button carries data-confirm
            // (as Reject on an approval card does). Dismiss changes nothing.
            if ( ! ( yield confirmButton( btn, { danger: true } ) ) ) return;

            const i18n = ( window.jetonomyData && window.jetonomyData.i18n ) || {};
            const base = ( ( window.jetonomyData && window.jetonomyData.restBase ) || '' ).replace( /\/+$/, '' );
            let path = endpoint + flagId + '/resolve';
            if ( base && 0 === path.indexOf( base ) ) path = path.slice( base.length );

            const buttons = card.querySelectorAll( '.jt-mod-resolve' );
            buttons.forEach( ( b ) => { b.disabled = true; } );

            const res = yield window.jetonomyRest.restFetch( path, {
                method: 'POST',
                body: { status: resolution },
            } );
            if ( ! res.ok ) {
                buttons.forEach( ( b ) => { b.disabled = false; } );
                const existing = card.querySelector( '.jt-mod-flag-error' );
                if ( existing ) existing.remove();
                const p = document.createElement( 'p' );
                p.className = 'jt-mod-flag-error';
                p.setAttribute( 'role', 'alert' );
                p.textContent = ( res.data && res.data.message ) || i18n.resolveFailed || 'Could not resolve flag. Please try again.';
                card.appendChild( p );
                return;
            }
            // Re-render the queue from the server: the counts, tab badges and
            // empty state come back right, and the router keeps its own view of
            // the region, so the next tab click stays a soft navigation. A hand
            // removal here made that click a full page load (regionDirty).
            try {
                yield reloadRegion();
            } catch ( e ) {
                window.location.reload(); // the flag is resolved; never leave a stale card
            }
        },

        // ── Space danger zone (1.9.4) ──
        // DELETE /spaces/{id} already supported both modes and enforced
        // allow_space_admin_purge; nothing on the frontend called it, so the
        // setting promised space admins something only wp-admin could deliver.
        *deleteSpace() {
            const btn = getElement().ref;
            const id   = parseInt( btn.getAttribute( 'data-space-id' ), 10 );
            const mode = btn.getAttribute( 'data-mode' ) || 'transfer';
            if ( ! id ) return;

            const i18n    = ( window.jetonomyData && window.jetonomyData.i18n ) || {};
            const title   = btn.getAttribute( 'data-space-title' ) || '';
            const message = btn.getAttribute( 'data-confirm' ) || '';
            const section = btn.closest( '.jt-danger-zone' );
            const errorEl = section && section.querySelector( '[data-jt-delete-error]' );

            // Purge asks the admin to TYPE the space name; archive is a plain
            // confirm. Matching the weight of the gate to the weight of the
            // action is the point — the same split admin-common.js makes.
            let confirmed;
            if ( 'purge' === mode && title && 'function' === typeof window.jetonomyPrompt ) {
                const typed = yield window.jetonomyPrompt( message, {
                    requireMatch: title,
                    placeholder: title,
                    danger: true,
                    confirmLabel: i18n.purgeConfirmLabel || 'Delete permanently',
                } );
                // null = cancelled. A mismatch cannot reach here (the button
                // stays disabled) but re-check anyway: the dialog is
                // convenience, never the control.
                confirmed = null !== typed && String( typed ).trim() === title;
            } else {
                confirmed = yield jetonomyConfirm( message );
            }
            if ( ! confirmed ) return;

            if ( errorEl ) { errorEl.hidden = true; errorEl.textContent = ''; }
            const buttons = section ? section.querySelectorAll( '.jt-space-delete' ) : [ btn ];
            buttons.forEach( ( b ) => { b.disabled = true; } );

            const res = yield window.jetonomyRest.restFetch( '/spaces/' + id + '?mode=' + encodeURIComponent( mode ), {
                method: 'DELETE',
            } );

            if ( ! res.ok ) {
                buttons.forEach( ( b ) => { b.disabled = false; } );
                if ( errorEl ) {
                    // The route's own messages are written for humans — "No one
                    // else can take over this space", "restricted to site
                    // administrators" — so surface them rather than a generic.
                    errorEl.textContent = ( res.data && res.data.message ) || i18n.deleteFailed || 'Could not delete. Please try again.';
                    errorEl.hidden = false;
                } 
                return;
            }

            // A purge is QUEUED, not immediate, so the space may still resolve
            // for a moment. Leaving the admin on an edit form for a space that
            // is draining is the wrong place to stand — send them to the
            // community root for a purge, back to the space for an archive.
            window.location.assign( btn.getAttribute( 'data-redirect' ) || '/' );
        },

        // Hidden spaces must be invite-only (the server refuses anything else).
        // Keep the two selects consistent as they change and say why, the same
        // coupling the wp-admin form has.
        syncJoinPolicy() {
            const changed = getElement().ref;
            const form    = changed && changed.form;
            if ( ! form ) return;
            const vis  = form.querySelector( '[name="visibility"]' );
            const join = form.querySelector( '[name="join_policy"]' );
            const hint = form.querySelector( '[data-jt-visibility-hint]' );
            if ( ! vis || ! join ) return;

            let message = '';
            if ( 'hidden' === vis.value && 'invite' !== join.value ) {
                if ( changed === vis ) {
                    join.value = 'invite';
                    message = hint ? hint.dataset.msgForces : '';
                } else {
                    vis.value = 'private';
                    message = hint ? hint.dataset.msgRequires : '';
                }
            } else if ( 'private' === vis.value && 'open' === join.value ) {
                // Private always means request or invite.
                if ( changed === vis ) {
                    join.value = 'approval';
                    message = hint ? hint.dataset.msgPrivateForces : '';
                } else {
                    vis.value = 'public';
                    message = hint ? hint.dataset.msgOpenRequires : '';
                }
            }
            if ( hint ) {
                hint.textContent = message || '';
                hint.hidden = ! message;
            }
        },

        // Brings an archived space back; the route allows only its owner or a site admin.
        *unarchiveSpace() {
            const btn     = getElement().ref;
            const id      = parseInt( btn.getAttribute( 'data-space-id' ), 10 );
            const section = btn.closest( '.jt-danger-zone' );
            const errorEl = section && section.querySelector( '[data-jt-delete-error]' );
            if ( ! id ) return;

            if ( errorEl ) { errorEl.hidden = true; errorEl.textContent = ''; }
            btn.disabled = true;

            const res = yield window.jetonomyRest.restFetch( '/spaces/' + id, {
                method: 'PATCH',
                body: { status: 'active' },
            } );

            if ( ! res.ok ) {
                btn.disabled = false;
                if ( errorEl ) {
                    const i18n = ( window.jetonomyData && window.jetonomyData.i18n ) || {};
                    errorEl.textContent = ( res.data && res.data.message ) || i18n.unarchiveFailed || 'Could not unarchive. Please try again.';
                    errorEl.hidden = false;
                }
                return;
            }
            window.location.reload();
        },

        // ── Awaiting-approval queue (1.9.4) ──
        // Posts to the SPACE-scoped route the card carries, not the site-wide
        // /moderation/{action}/... one. The site-wide route requires the
        // jetonomy_moderate capability, which a space moderator does not hold,
        // so using it here would render Approve buttons that can only 403 for
        // exactly the people the frontend queue exists to serve.
        *moderateApproval() {
            const btn  = getElement().ref;
            const card = btn.closest( '.jt-mod-approval' );
            if ( ! card ) return;

            const action   = btn.getAttribute( 'data-action-name' );
            const kind     = card.getAttribute( 'data-object-kind' );
            const objectId = parseInt( card.getAttribute( 'data-object-id' ), 10 );
            const endpoint = card.getAttribute( 'data-act-endpoint' );
            if ( ! action || ! kind || ! objectId || ! endpoint ) return;

            const i18n = ( window.jetonomyData && window.jetonomyData.i18n ) || {};

            // Reject is destructive, so its button carries data-confirm.
            // Approve does not — it is the outcome the author already asked for.
            if ( ! ( yield confirmButton( btn, { danger: true } ) ) ) return;

            const base = ( ( window.jetonomyData && window.jetonomyData.restBase ) || '' ).replace( /\/+$/, '' );
            let path = endpoint + action + '/' + kind + '/' + objectId;
            if ( base && 0 === path.indexOf( base ) ) path = path.slice( base.length );

            // A button can name its own route instead - the Trash tab's
            // "Delete permanently" is DELETE /posts|replies/{id}?force=true,
            // not a moderation status change.
            const method = btn.getAttribute( 'data-rest-method' ) || 'POST';
            if ( btn.getAttribute( 'data-rest-path' ) ) path = btn.getAttribute( 'data-rest-path' );

            const buttons = card.querySelectorAll( '.jt-mod-approve' );
            buttons.forEach( ( b ) => { b.disabled = true; } );

            // Name the status the card showed, so a stale card (another moderator
            // already acted) is refused with 409 instead of undoing their call.
            const from = card.getAttribute( 'data-object-status' );
            const res  = yield window.jetonomyRest.restFetch( path, 'POST' === method && from ? { method, body: { from } } : { method } );
            if ( ! res.ok ) {
                // Re-enable rather than strand the row. Only a 409/404 means another
                // moderator already handled it; status 0 never reached the server.
                buttons.forEach( ( b ) => { b.disabled = false; } );
                const existing = card.querySelector( '.jt-mod-flag-error' );
                if ( existing ) existing.remove();
                const p = document.createElement( 'p' );
                p.className = 'jt-mod-flag-error';
                p.setAttribute( 'role', 'alert' );
                if ( 0 === res.status ) {
                    p.textContent = i18n.networkErrorRetry || 'Network error. Please try again.';
                } else if ( res.data && res.data.message ) {
                    p.textContent = res.data.message;
                } else if ( 409 === res.status || 404 === res.status ) {
                    p.textContent = i18n.approvalFailed || 'Could not update this submission. It may have been handled by another moderator.';
                } else {
                    p.textContent = i18n.saveFailed || 'Could not save changes.';
                }
                card.appendChild( p );
                return;
            }

            const container = card.parentNode;
            card.remove();

            // Keep the server-rendered counts honest without a reload: the header
            // badge, this tab's count, and the active sub-tab's count all drop by
            // one. Replace only the numeric run so localized text survives.
            const decrement = ( el, removeAtZero ) => {
                if ( ! el ) return;
                const next = Math.max( 0, ( parseInt( el.getAttribute( 'data-count' ), 10 ) || parseInt( el.textContent, 10 ) || 0 ) - 1 );
                if ( removeAtZero && next <= 0 ) { el.remove(); return; }
                if ( el.hasAttribute( 'data-count' ) ) el.setAttribute( 'data-count', String( next ) );
                el.textContent = el.textContent.replace( /\d+/, String( next ) );
            };
            decrement( document.querySelector( '.jt-held-count' ), true );
            decrement( document.querySelector( '.jt-profile-tab.active .jt-tab-count' ), true );
            decrement( document.querySelector( '.jt-subtab.active .jt-tab-count' ), false );

            if ( container && ! container.querySelector( '.jt-mod-approval' ) && container.parentNode ) {
                const wrapper = document.createElement( 'div' );
                wrapper.className = 'jt-empty';
                const msg = document.createElement( 'div' );
                msg.className = 'jt-empty-text';
                msg.textContent = container.getAttribute( 'data-empty-text' ) || i18n.approvalsClean || 'Nothing left awaiting approval.';
                wrapper.appendChild( msg );
                container.parentNode.replaceChild( wrapper, container );
            }
        },

        // ── Reply submission ──
        *submitReply() {
            const el = getElement();
            const postId = el.ref.dataset.postId || state.currentPostId;
            const replyTo = el.ref.dataset.replyTo || state.composerReplyTo || null;

            // Find the closest editor container (the .jt-editor wrapper)
            const editorWrap = el.ref.closest( '.jt-editor' );
            const body = editorWrap?.querySelector( '[contenteditable]' )
                || document.getElementById( `jt-composer-${ postId }` );
            if ( ! body ) return;

            const ctx = getContext();
            // An editor the member typed in and cleared still holds a <br>, so test
            // for text or media (composer.js's own "empty" rule), and say what is
            // missing instead of silently refusing.
            if ( ! ( body.textContent || '' ).trim() && ! body.querySelector( 'img, video, iframe, audio, hr, table, blockquote, pre' ) ) {
                ctx.error = ctx.emptyError || state.i18n?.failedSave || 'Failed to save.';
                jtFlagField( body, editorWrap?.querySelector( '.jt-editor-error' ), () => { ctx.error = ''; } );
                body.focus();
                return;
            }
            ctx.error = '';
            ctx.submitting = true;

            // Only include parent_id when it resolves to a positive integer.
            // Passing null/undefined/"null" would fail REST schema validation.
            const rawParentId = state.replyToId || ( replyTo ? parseInt( replyTo, 10 ) : null );
            const parentId    = rawParentId && Number.isInteger( rawParentId ) && rawParentId > 0
                ? rawParentId
                : null;

            // Get CAPTCHA token if a provider is active. The Turnstile input
            // is scoped to THIS composer's widget — a thread page can hold
            // several reply composers, each with its own container.
            let captchaToken = '';
            if ( window.jetonomyCaptcha ) {
                if ( window.jetonomyCaptcha.provider === 'recaptcha_v3' && window.grecaptcha ) {
                    captchaToken = yield new Promise( ( r ) => window.grecaptcha.execute( window.jetonomyCaptcha.siteKey, { action: 'submit' } ).then( r ) );
                } else if ( window.jetonomyCaptcha.provider === 'turnstile' ) {
                    const tsScope = editorWrap || document;
                    const tsInput = tsScope.querySelector( '[name="cf-turnstile-response"]' );
                    captchaToken = tsInput ? ( tsInput.value || '' ) : '';
                }
            }

            try {
                const privateBox = editorWrap?.querySelector( '[data-jt-reply-private]' );
                const payload = {
                    content: body.innerHTML,
                    ...( parentId && { parent_id: parentId } ),
                    ...( captchaToken && { captcha_token: captchaToken } ),
                    ...( privateBox?.checked && { is_private: true } ),
                };

                // Generic pre-submit extension point (mirrors composePost's
                // `jetonomy:before-post-submit` below). Additive/stackable —
                // any script can listen and mutate `detail.payload` in place
                // before the REST call fires, without owning/replacing the
                // submit action itself. Pro's anonymous-posting extension
                // uses this to add `is_anonymous`.
                document.dispatchEvent( new CustomEvent( 'jetonomy:before-reply-submit', { detail: { editor: editorWrap, payload } } ) );

                const response = yield window.jetonomyRest.restFetch(
                    `/posts/${ postId }/replies`,
                    {
                        method: 'POST',
                        body: payload,
                    }
                );

                if ( response.ok ) {
                    const payload = response.data || {};
                    // Held for moderation -> not visible yet; tell the user, clear,
                    // don't append.
                    if ( 'pending' === payload.status || 'spam' === payload.status ) {
                        body.innerHTML = '';
                        if ( window.bnToast ) window.bnToast( state.i18n?.pendingReplyNotice || 'Your reply is awaiting moderation and will appear once approved.' );
                    } else {
                        // Top-level replies append in place; nested replies and any
                        // append miss fall back to a full reload.
                        const appended = ! parentId && payload.id
                            ? yield appendNewReply( payload.id )
                            : false;
                        const lastPage = ! appended && ! parentId ? lastReplyPageUrl( payload.id ) : '';
                        if ( appended ) {
                            body.innerHTML = '';
                            state.replyToId = null;
                            state.replyToAuthor = '';
                        } else if ( lastPage && lastPage.split( '#' )[ 0 ] !== window.location.href.split( '#' )[ 0 ] ) {
                            // A long thread: the new reply is on a later page, so go there.
                            window.location.assign( lastPage );
                        } else {
                            window.location.reload();
                        }
                    }
                } else {
                    const err = response.data || {};
                    if ( window.bnToast ) window.bnToast( err.message || state.i18n?.failedSave || 'Failed to save.' );
                }
            } catch {
                if ( window.bnToast ) window.bnToast( state.i18n?.networkError || 'Network error. Please try again.' );
            } finally {
                ctx.submitting = false;
            }
        },

        // ── Publish mode menu ──
        //
        // Migrated to jetonomySmartDropdown. Previous
        // implementation used state.publishMenuOpen + data-wp-bind--hidden,
        // which couldn't flip placement when the trigger sat near the
        // viewport bottom. The shared primitive handles flip/outside-click/
        // Escape for free. We still flip state.publishMenuOpen for
        // backwards-compat (other code may read it) and as a paper trail.
        togglePublishMenu( event ) {
            const trigger = ( event && ( event.currentTarget || event.target?.closest( '.jt-publish-mode__toggle' ) ) ) || getElement()?.ref;
            if ( ! trigger ) return;
            const menu = trigger.closest( '.jt-publish-mode' );
            const panel = menu?.querySelector( '.jt-publish-mode__menu' );
            if ( ! panel ) return;

            if ( ! trigger._jtDropdown ) {
                trigger._jtDropdown = window.jetonomySmartDropdown( trigger, panel, {
                    placement: 'bottom-end',
                    group: 'jt-publish',
                    closeOnOutside: true,
                    closeOnEscape: true,
                    onOpen: () => { state.publishMenuOpen = true; },
                    onClose: () => { state.publishMenuOpen = false; },
                } );
                panel.style.display = 'none';
            }
            trigger._jtDropdown.toggle();
        },

        // Helper — close every open publish-mode dropdown on the page. The
        // select* actions below all need this and the smartDropdown group
        // mechanism is per-trigger, so we walk the DOM.
        _closePublishMenus() {
            document.querySelectorAll( '.jt-publish-mode__toggle' ).forEach( ( t ) => {
                if ( t._jtDropdown && t._jtDropdown.isOpen ) t._jtDropdown.close();
            } );
            state.publishMenuOpen = false;
        },

        selectPublishNow() {
            const ctx = getContext();
            ctx.postStatus    = 'publish';
            ctx.showScheduler = false;
            actions._closePublishMenus();
            state.submitLabel = actions._submitLabelFor( ctx );
        },

        selectSaveDraft() {
            const ctx = getContext();
            ctx.postStatus    = 'draft';
            ctx.showScheduler = false;
            actions._closePublishMenus();
            state.submitLabel = actions._submitLabelFor( ctx );
        },

        selectSchedule() {
            const ctx = getContext();
            ctx.postStatus    = 'draft';
            ctx.showScheduler = true;
            actions._closePublishMenus();
            state.submitLabel = actions._submitLabelFor( ctx );
        },

        // The composer's submit label for its current publish mode. Every
        // place that sets the label routes through here, so Publish now reads
        // in the space type's own words (state.publishLabel, set by the
        // composer page: "Post Question", "Submit Idea", ...) and an idle or
        // failed submit never swaps Save Draft / Schedule for a publish label.
        _submitLabelFor( ctx ) {
            if ( ctx?.showScheduler ) {
                return state.i18n?.schedule || 'Schedule';
            }
            if ( 'draft' === ctx?.postStatus ) {
                return state.i18n?.saveDraft || 'Save Draft';
            }
            return state.publishLabel || 'Post Topic';
        },

        // ── Shared post-compose generator (1.4.3) ──
        //
        // Single submission path used by BOTH the full new-post page and the
        // inline embed. The previous codebase had two parallel implementations
        // (`submitNewPost` for the page, `composeTopicSubmit` for the embed)
        // that drifted on private-flag handling, error surfaces, and the
        // server-side endpoint. composePost collapses them onto one function
        // whose behaviour is controlled by per-flag callbacks so the embed can
        // opt out of tags / scheduler / CAPTCHA while still going through the
        // same validation, REST plumbing, and post-success branching.
        //
        // Required opts:
        //   requireTitle    Boolean — when false, empty title is allowed (feed spaces).
        //   collectTags     Boolean — read `[name="tags"]` and split on commas.
        //   collectPrefix   Boolean — read `[name="prefix"]`.
        //   collectPrivate  Boolean — read `[name="is_private"]` checkbox.
        //   collectSchedule Boolean — read `[name="published_*"]` and merge into ISO.
        //   collectCaptcha  Boolean — query the active CAPTCHA provider for a token.
        //   bodySource      'editor' (read contenteditable .innerHTML) | 'textarea'.
        //   errorSink       'state'   (write to state.submitError) |
        //                   'context' (write to getContext().error).
        //   extraPayload    Optional (form) => object — Pro extensions inject fields.
        //   onSuccess       Optional (data) => void  — caller overrides redirect.
        *composePost( event, opts ) {
            if ( event && typeof event.preventDefault === 'function' ) {
                event.preventDefault();
            }

            const o          = opts || {};
            const ctx        = getContext();
            const writeError = ( msg ) => {
                if ( 'context' === o.errorSink ) {
                    ctx.error = msg || '';
                } else {
                    state.submitError = msg || '';
                }
            };

            // Reset prior error before doing anything else so a retry doesn't
            // show two errors stacked.
            writeError( '' );

            // The page surface uses a top-level submit chrome (state.*); the
            // embed surface uses per-instance context.submitting. Drive both
            // so a single helper covers both. setBusy/setIdle are no-ops on
            // the path that doesn't own a particular field.
            const setBusy = () => {
                state.isSubmitting = true;
                ctx.submitting     = true;
                // Close any open publish-mode dropdown when we start a
                // submission so the menu doesn't linger over the post-success
                // toast or redirect. _closePublishMenus also flips
                // state.publishMenuOpen for any legacy bindings.
                if ( typeof actions._closePublishMenus === 'function' ) {
                    actions._closePublishMenus();
                } else {
                    state.publishMenuOpen = false;
                }
                if ( 'state' === o.errorSink ) {
                    state.submitLabel = state.i18n?.posting || 'Posting...';
                }
            };
            const setIdle = () => {
                state.isSubmitting = false;
                ctx.submitting     = false;
                if ( 'state' === o.errorSink ) {
                    state.submitLabel = actions._submitLabelFor( ctx );
                }
            };

            setBusy();

            // Resolve the form root. For the page composer event.target is the
            // form (form submit event); for the embed it's the inner form
            // wrapping compose-fields. Either way we need a query root for
            // every field lookup so the dispatch works the same.
            const form = getElement()?.ref
                || ( event && event.target && event.target.closest ? event.target.closest( 'form' ) : null )
                || document.getElementById( 'jt-new-post-form' )
                || document.querySelector( '.jt-compose-topic-embed .jt-compose-topic-form' );

            if ( ! form ) {
                writeError( state.i18n?.failedSave || 'Failed to save.' );
                setIdle();
                return;
            }

            // ── Title ─────────────────────────────────────────────────────────
            // Feed spaces post UNTITLED — opts.requireTitle is false. When the
            // title input was rendered but the space type flipped to feed via
            // JS (picker mode), we still read whatever the user typed but
            // don't block submit on emptiness. The server is the source of
            // truth on "must this space have a title" — sending '' for a feed
            // space is a valid request.
            // The message box the error lands in: the embed keeps one per
            // instance inside its form, the page composer one bound to state.
            const errEl = 'context' === o.errorSink
                ? form.querySelector( '.jt-compose-topic-error' )
                : document.querySelector( '[data-wp-text="state.submitError"]' );
            const fieldError = ( field, msg ) => {
                writeError( msg );
                jtFlagField( field, errEl, () => writeError( '' ) );
                setIdle();
            };

            const titleInput = form.querySelector( '[name="title"]' );
            const title      = titleInput ? ( titleInput.value || '' ).trim() : '';
            if ( false !== o.requireTitle && ! title ) {
                fieldError( titleInput, state.i18n?.titleRequired || 'Please enter a title for your topic.' );
                return;
            }

            // ── Body ──────────────────────────────────────────────────────────
            // `editor` mode reads innerHTML so we preserve formatting; we
            // additionally validate against textContent because an
            // "interacted-then-cleared" contenteditable holds <br>/&nbsp; in
            // innerHTML which is truthy and would otherwise cause a
            // silent submit-fail when the body is empty.
            // `textarea` mode reads .value directly.
            let content      = '';
            let contentPlain = '';
            const bodyField  = 'textarea' === o.bodySource
                ? form.querySelector( 'textarea[name="content"], .jt-compose-topic-body' )
                : form.querySelector( '[contenteditable]' );
            if ( 'textarea' === o.bodySource ) {
                content      = bodyField ? ( bodyField.value || '' ).trim() : '';
                contentPlain = content;
            } else {
                content      = bodyField ? ( bodyField.innerHTML || '' ).trim() : '';
                contentPlain = bodyField ? ( bodyField.textContent || '' ).trim() : '';
            }
            if ( ! contentPlain ) {
                fieldError( bodyField, state.i18n?.bodyRequired || 'Please add some details before posting.' );
                return;
            }

            // ── Tags / Prefix / Private ───────────────────────────────────────
            const tagsRaw  = o.collectTags ? ( form.querySelector( '[name="tags"]' )?.value?.trim() || '' ) : '';
            const tags     = tagsRaw ? tagsRaw.split( ',' ).map( t => t.trim() ).filter( Boolean ) : [];
            const prefix   = o.collectPrefix ? ( form.querySelector( '[name="prefix"]' )?.value || '' ) : '';
            const isPrivate = o.collectPrivate
                ? !! form.querySelector( '[name="is_private"]' )?.checked
                : false;

            // ── Schedule ──────────────────────────────────────────────────────
            // Two native inputs (date + hour + minute) get merged into an
            // ISO-like local datetime so Firefox's missing time-picker
            // popup doesn't block scheduling.
            const postStatus = ctx.postStatus || 'publish';
            let publishedAt  = '';
            if ( o.collectSchedule && ctx.showScheduler ) {
                // Date AND time are both required. A missing time would fall back to midnight, so
                // "today, no time picked" would already be in the past and go live at the next run.
                // The server rejects a past or time-less schedule too; this only saves the trip.
                publishedAt = jtScheduleValue( form );
            }
            if ( o.collectSchedule && 'draft' === postStatus && ctx.showScheduler && ! publishedAt ) {
                // Point at the first of date / hour / minute still empty.
                const missing = [ 'published_date', 'published_hour', 'published_minute' ]
                    .map( ( n ) => form.querySelector( `[name="${ n }"]` ) )
                    .find( ( f ) => f && ! ( f.value || '' ).trim() );
                fieldError( missing || null, state.i18n?.scheduleDateRequired || 'Please choose a publish date and time.' );
                return;
            }

            // ── CAPTCHA ───────────────────────────────────────────────────────
            // Turnstile input is read scoped to THIS form — the login block
            // or another composer on the same page has its own widget.
            let captchaToken = '';
            if ( o.collectCaptcha && window.jetonomyCaptcha ) {
                if ( window.jetonomyCaptcha.provider === 'recaptcha_v3' && window.grecaptcha ) {
                    captchaToken = yield new Promise( ( r ) => window.grecaptcha.execute( window.jetonomyCaptcha.siteKey, { action: 'submit' } ).then( r ) );
                } else if ( window.jetonomyCaptcha.provider === 'turnstile' ) {
                    const tsInput = form.querySelector( '[name="cf-turnstile-response"]' );
                    captchaToken  = tsInput ? ( tsInput.value || '' ) : '';
                }
            }

            // ── Payload ───────────────────────────────────────────────────────
            const payload = {
                title,
                content,
                tags,
                status: postStatus,
                prefix,
                is_private: isPrivate,
            };
            if ( publishedAt ) payload.published_at = publishedAt;
            if ( captchaToken ) payload.captcha_token = captchaToken;
            // One id per submit until it succeeds: a retry after a lost response returns the same topic, never a second
            // copy. Cleared on success, so the next save from this form (a draft, then Publish) is a new request.
            if ( ! form.dataset.jtRequestId ) {
                form.dataset.jtRequestId = ( window.crypto && typeof window.crypto.randomUUID === 'function' )
                    ? window.crypto.randomUUID()
                    : Date.now().toString( 36 ) + Math.random().toString( 36 ).slice( 2, 12 );
            }
            payload.client_request_id = form.dataset.jtRequestId;

            // Pro custom-field inputs collected via the shared collector
            // (window.jetonomyCollectCustomFields). Empty when the extension is off
            // (no inputs) so the key is omitted and the server listener no-ops.
            const customFields = window.jetonomyCollectCustomFields ? window.jetonomyCollectCustomFields( form ) : {};
            if ( Object.keys( customFields ).length > 0 ) {
                payload.custom_fields = customFields;
            }

            if ( typeof o.extraPayload === 'function' ) {
                const extras = o.extraPayload( form ) || {};
                Object.assign( payload, extras );
            }

            // Generic pre-submit extension point. Unlike `extraPayload`
            // (single-owner, wired via the `jetonomy_new_post_submit_action`
            // filter that replaces the whole submit action), this event is
            // additive/stackable — any number of scripts can listen and
            // mutate `detail.payload` in place before the REST call fires.
            // Pro's anonymous-posting extension uses this to add
            // `is_anonymous` without needing its own submit-action override.
            document.dispatchEvent( new CustomEvent( 'jetonomy:before-post-submit', { detail: { form, payload } } ) );

            // ── Request ───────────────────────────────────────────────────────
            // restFetch (1.4.3) wraps fetch, refreshes nonce on 403, and
            // normalises the response into { ok, status, data }. Using it here
            // means a stale nonce does not eat the post silently.
            if ( ! window.jetonomyRest || typeof window.jetonomyRest.restFetch !== 'function' ) {
                writeError( state.i18n?.failedSave || 'Failed to save.' );
                setIdle();
                return;
            }

            const result = yield window.jetonomyRest.restFetch(
                `/spaces/${ ctx.spaceId }/posts`,
                { method: 'POST', body: payload }
            );

            if ( ! result.ok ) {
                const errMsg = ( result.data && result.data.message )
                    ? result.data.message
                    : ( state.i18n?.failedSave || 'Failed to save.' );
                // Inline only: the form's role="alert" line already announces
                // it, and a toast on top showed the same words twice.
                writeError( errMsg );
                setIdle();
                return;
            }

            // ── Success ───────────────────────────────────────────────────────
            delete form.dataset.jtRequestId;
            const data    = result.data || {};
            const dataId  = data.id || data.data?.id;
            const status  = data.status || data.data?.status || 'publish';
            const slug    = data.slug || data.data?.slug || '';
            const spaceSlug = data.space_slug || data.data?.space_slug || ctx.spaceSlug || '';

            if ( typeof o.onSuccess === 'function' ) {
                o.onSuccess( data );
                return;
            }

            if ( ! dataId ) {
                // Server returned 2xx with no id — fall back to a reload so
                // the user still lands somewhere meaningful.
                window.location.reload();
                return;
            }

            // Draft, scheduled or held for approval: leave the form for the
            // saved item, the same as a published topic. Staying put with the
            // fields still filled (and the button reset to "Post Topic") made
            // the natural next click queue a second copy. The item's page says
            // whether it is a draft, scheduled, or pending review (its author
            // may open it).
            if ( ( 'draft' === status || 'pending' === status ) && slug && spaceSlug && state.communityBase ) {
                window.location.href = `${ state.communityBase }/s/${ spaceSlug }/t/${ slug }/`;
                return;
            }
            if ( 'draft' === status ) {
                setIdle();
                if ( window.bnToast ) window.bnToast( state.i18n?.draftSaved || 'Draft saved. You can find it in your profile under Drafts.' );
                return;
            }
            if ( 'pending' === status || 'spam' === status ) {
                setIdle();
                if ( window.bnToast ) window.bnToast( state.i18n?.pendingNotice || 'Your post is awaiting moderation and will appear once approved.' );
                return;
            }

            if ( slug && spaceSlug && state.communityBase ) {
                window.location.href = `${ state.communityBase }/s/${ spaceSlug }/t/${ slug }/`;
                return;
            }
            // Last-resort fallback for embed hosts where communityBase isn't
            // localized — hard reload so the user can confirm their post
            // landed.
            window.location.reload();
        },

        // Thin wrapper used by the full new-post page. The form's
        // `data-wp-on--submit` binding (filterable as
        // `jetonomy_new_post_submit_action`) targets this name; Pro extensions
        // (e.g. the Polls builder) replace it with their own action which
        // calls composePost with extraPayload. Keeping this wrapper avoids
        // breaking any third-party customisation that already overrides it.
        *submitNewPost( event ) {
            // Feed spaces are untitled by design — the server derives a title
            // from the body. Mirror the inline-embed behaviour so the full
            // new-post page doesn't block a feed status update for lacking a
            // title (the page seeds spaceType into the form's data-wp-context).
            const requireTitle = ( 'feed' !== ( getContext().spaceType || '' ) );
            yield actions.composePost( event, {
                requireTitle,
                collectTags:     true,
                collectPrefix:   true,
                collectPrivate:  true,
                collectSchedule: true,
                collectCaptcha:  true,
                bodySource:      'editor',
                errorSink:       'state',
            } );
        },

        // ── Profile save ──
        // ── Local avatar ──
        // Upload goes through the existing POST /media pipeline (uploads
        // gate + auto-alt); the resulting URL is staged in the hidden
        // avatar_url input and persisted by saveProfile's PATCH /users/me.
        chooseAvatar() {
            document.getElementById( 'jt-avatar-file' )?.click();
        },

        *avatarFileSelected( event ) {
            const input = event.target;
            const file  = input.files && input.files[0];
            if ( ! file ) return;

            // Animated GIFs lose their animation when redrawn to a canvas,
            // so they skip the cropper and upload as chosen. Everything
            // else goes through the square-crop dialog first.
            if ( 'image/gif' === file.type || ! window.HTMLDialogElement ) {
                yield* avatarUpload( file, input );
                return;
            }

            const dialog = document.getElementById( 'jt-avatar-crop' );
            const img    = document.getElementById( 'jt-crop-image' );
            if ( ! dialog || ! img ) {
                yield* avatarUpload( file, input );
                return;
            }

            avatarCrop.file  = file;
            avatarCrop.input = input;
            avatarCrop.scale = 1;
            avatarCrop.x     = 0;
            avatarCrop.y     = 0;

            const url = URL.createObjectURL( file );
            yield new Promise( ( resolve, reject ) => {
                img.onload  = resolve;
                img.onerror = reject;
                img.src     = url;
            } ).catch( () => {} );
            avatarCrop.url = url;

            const zoom = document.getElementById( 'jt-crop-zoom' );
            if ( zoom ) zoom.value = '100';
            avatarCropBindDrag();
            // Layout AFTER showModal - a closed <dialog> is display:none, so
            // the viewport measures 0 wide until it is actually open.
            dialog.showModal();
            avatarCropLayout();
        },

        avatarCropZoom( event ) {
            avatarCrop.scale = Math.max( 1, parseInt( event.target.value, 10 ) / 100 );
            avatarCropLayout();
        },

        avatarCropCancel() {
            avatarCropClose();
        },

        *avatarCropApply() {
            const blob = yield avatarCropRender();
            const { file, input } = avatarCrop;
            avatarCropClose();
            if ( ! blob || ! file || ! input ) return;
            const name    = file.name.replace( /\.[a-z0-9]+$/i, '' ) + ( 'image/png' === blob.type ? '.png' : '.jpg' );
            const cropped = new File( [ blob ], name, { type: blob.type } );
            yield* avatarUpload( cropped, input );
        },

        removeAvatar( event ) {
            const btn    = event.target.closest( 'button' );
            const form   = btn?.closest( 'form' );
            const hidden = form?.querySelector( '[name="avatar_url"]' );
            if ( hidden ) hidden.value = '';

            const preview = document.getElementById( 'jt-avatar-preview' );
            if ( preview && preview.dataset.defaultSrc ) preview.src = preview.dataset.defaultSrc;
            btn?.setAttribute( 'hidden', '' );
        },

        // Mirror of PHP display_name_choices(): rebuild the "Display name
        // publicly as" options as the member types, so the select never offers
        // a stale permutation and never omits one they just created. The server
        // re-derives and re-validates the same list - this is convenience, not
        // the security boundary.
        refreshDisplayNameChoices() {
            const form = getElement().ref.closest( 'form' );
            if ( ! form ) return;
            const select = form.querySelector( '[data-jt-display-name]' );
            if ( ! select ) return;

            const val = name => ( form.querySelector( '[name="' + name + '"]' )?.value || '' ).trim();
            const first = val( 'first_name' );
            const last  = val( 'last_name' );

            const choices = [
                select.dataset.jtCurrent || select.value,
                select.dataset.jtLogin || '',
                val( 'nickname' ),
                first,
                last,
                ( first + ' ' + last ).trim(),
                ( last + ' ' + first ).trim(),
            ].map( s => s.trim() ).filter( Boolean );

            const unique = [ ...new Set( choices ) ];
            const keep = select.value;
            select.textContent = '';
            unique.forEach( name => {
                const opt = document.createElement( 'option' );
                opt.value = name;
                opt.textContent = name;
                select.appendChild( opt );
            } );
            // Keep the member's current pick if it survived the edit, else fall
            // back to the first option rather than leaving the select blank.
            select.value = unique.includes( keep ) ? keep : ( unique[ 0 ] || '' );
        },

        *saveProfile( event ) {
            event.preventDefault();
            const ctx = getContext();
            state.isSubmitting = true;

            const form = getElement().ref;
            const displayName = form.querySelector('[name="display_name"]')?.value;
            const bio = form.querySelector('[name="bio"]')?.value;

            // Collect notification preferences from toggle checkboxes.
            const notifPrefs = {};
            form.querySelectorAll( '[name^="notification_preferences"]' ).forEach( input => {
                const match = input.name.match( /\[(\w+)\]\[(\w+)\]/ );
                if ( match ) {
                    const [ , type, channel ] = match;
                    if ( ! notifPrefs[ type ] ) notifPrefs[ type ] = {};
                    notifPrefs[ type ][ channel ] = input.checked;
                }
            } );

            // Pro custom-field inputs collected via the shared collector
            // (window.jetonomyCollectCustomFields). Empty object when Pro /
            // custom-fields disabled — no inputs render and the extra PATCH below
            // is skipped.
            const customFields = window.jetonomyCollectCustomFields ? window.jetonomyCollectCustomFields( form ) : {};

            const payload = { display_name: displayName, bio };
            // Name parts travel with the save so the server can validate the
            // chosen display name against what the member is submitting, not
            // only against what is already stored.
            [ 'first_name', 'last_name', 'nickname' ].forEach( key => {
                const field = form.querySelector( '[name="' + key + '"]' );
                if ( field ) {
                    payload[ key ] = field.value;
                }
            } );
            // Local avatar: the hidden input carries the URL of
            // the uploaded attachment ('' = removed → Gravatar fallback).
            const avatarInput = form.querySelector( '[name="avatar_url"]' );
            if ( avatarInput ) {
                payload.avatar_url = avatarInput.value || '';
            }
            if ( Object.keys( notifPrefs ).length > 0 ) {
                payload.notification_preferences = notifPrefs;
            }

            // Master email opt-out checkbox. Always sent (boolean) so
            // unchecking clears the meta, not only checking sets it.
            const optOut = form.querySelector( '[name="email_opt_out"]' );
            if ( optOut ) {
                payload.email_opt_out = optOut.checked;
            }

            // "Show when I'm online": always sent, so unticking is saved as well as ticking.
            const showOnline = form.querySelector( '[name="show_online"]' );
            if ( showOnline ) {
                payload.show_online = showOnline.checked;
            }

            try {
                const response = yield window.jetonomyRest.restFetch(
                    `/users/me`,
                    {
                        method: 'PATCH',
                        body: payload,
                    }
                );
                if ( ! response.ok ) {
                    const err = response.data || {};
                    if ( window.bnToast ) window.bnToast( err.message || ( state.i18n?.failedSaveProfile || 'Failed to save profile.' ), 'error' );
                    return;
                }

                // Persist Pro custom-field values via Pro's dedicated endpoint.
                // 404 means the extension is off — silent skip so free still
                // redirects. Validation errors surface as a toast but don't
                // block the redirect: the core profile already saved.
                if ( Object.keys( customFields ).length > 0 ) {
                    const cfResponse = yield window.jetonomyRest.restFetch(
                        `/users/me/fields`,
                        {
                            method: 'PATCH',
                            body: customFields,
                        }
                    );
                    if ( ! cfResponse.ok && 404 !== cfResponse.status ) {
                        const cfErr = cfResponse.data || {};
                        if ( window.bnToast ) {
                            window.bnToast(
                                cfErr.message || ( state.i18n?.failedSaveProfile || 'Failed to save profile.' ),
                                'error'
                            );
                        }
                    }
                }

                // Pro's digest choice (rendered in the notification settings).
                // Saved only when changed: a member left on the site default
                // must not be pinned to it by an unrelated profile save.
                // 404 means the digest extension is off: nothing to save.
                const digest = form.querySelector( '[name="digest_frequency"]:checked' );
                if ( digest && ! digest.defaultChecked ) {
                    const dResponse = yield window.jetonomyRest.restFetch( '/users/me/digest-preferences', { method: 'PATCH', body: { frequency: digest.value } } );
                    if ( ! dResponse.ok && 404 !== dResponse.status && window.bnToast ) {
                        window.bnToast( ( dResponse.data && dResponse.data.message ) || ( state.i18n?.failedSaveProfile || 'Failed to save profile.' ), 'error' );
                    }
                }

                document.dispatchEvent( new CustomEvent( 'jetonomy:profileSaved', { detail: { form, payload, customFields } } ) );
                window.location.href = ctx.profileUrl;
            } catch {
                if ( window.bnToast ) window.bnToast( state.i18n?.networkError || 'Network error. Please try again.', 'error' );
            } finally {
                state.isSubmitting = false;
            }
        },

        // ── Compose Topic embed (1.3.7, refactored 1.4.3) ──
        // Inline topic composer usable on any WordPress page — fixed-space or
        // member picker. Submission goes through the shared composePost
        // generator; this layer only handles the picker-specific UX (space
        // selection updates title-field visibility based on the picked
        // space's type, body input syncing).
        composeTopicSelectSpace( e ) {
            const ctx     = getContext();
            const sel     = e.target;
            const spaceId = parseInt( sel.value, 10 ) || 0;
            // Resolve the picked space's type from the <option data-type="…">
            // marker the partial emits. Falls back to the server-built map on
            // context.spaceTypes if the option marker is missing (defensive).
            const opt       = sel.options ? sel.options[ sel.selectedIndex ] : null;
            const optType   = opt ? ( opt.getAttribute( 'data-type' ) || '' ) : '';
            const mapType   = ctx.spaceTypes ? ( ctx.spaceTypes[ spaceId ] || '' ) : '';
            const spaceType = optType || mapType;

            ctx.spaceId          = spaceId;
            ctx.spaceType        = spaceType;
            // Feed spaces hide the title input via data-wp-bind--hidden on the
            // title group; every other space type re-shows it.
            ctx.composeShowTitle = ( 'feed' !== spaceType );
            ctx.error            = '';
        },
        composeTopicTitleInput( e ) {
            const ctx = getContext();
            ctx.title = e.target.value;
            if ( ctx.error ) ctx.error = '';
        },
        composeTopicBodyInput( e ) {
            const ctx = getContext();
            ctx.body  = e.target.value;
            if ( ctx.error ) ctx.error = '';
        },
        *composeTopicSubmit( event ) {
            const ctx = getContext();
            ctx.error = '';

            // Picker mode demands a chosen space before anything else.
            if ( ! ctx.spaceId ) {
                ctx.error = state.i18n?.chooseSpace || 'Choose the space first.';
                const embed = getElement()?.ref?.closest( '.jt-compose-topic-embed' );
                jtFlagField( embed?.querySelector( '.jt-compose-topic-space' ), embed?.querySelector( '.jt-compose-topic-error' ), () => { ctx.error = ''; } );
                return;
            }

            // requireTitle follows the picked space's type — feed spaces are
            // untitled by design, so we only enforce a title on non-feed
            // spaces. composePost still reads the title field and submits
            // whatever is there.
            const requireTitle = ( 'feed' !== ( ctx.spaceType || '' ) );

            yield actions.composePost( event, {
                requireTitle,
                collectTags:     false,
                collectPrefix:   false,
                collectPrivate:  true, // embed must respect private flag.
                collectSchedule: false,
                collectCaptcha:  true, // posts endpoint verifies for low-trust users.
                bodySource:      'textarea',
                errorSink:       'context',
            } );
        },
    },

    callbacks: {
        // (Notification polling lives in header.js.)

        // Poll for new replies and show a sticky banner. Adaptive + visibility-
        // aware: pauses entirely while the tab is hidden, and backs the interval
        // off when nothing new arrives, so an abandoned tab stops hammering
        // /updates. Resets to the fast cadence on activity or when refocused.
        initReplyPolling() {
            // The element carrying data-wp-init (.jt-replies-section): present with or without replies, so a topic
            // with none yet still hears about the first one.
            const repliesSection = getElement()?.ref;
            if ( ! repliesSection || ! state.currentPostId ) return;

            const MIN_INTERVAL = 15000;   // active cadence
            const MAX_INTERVAL = 120000;  // idle ceiling (doubles 15->30->60->120)
            let interval  = MIN_INTERVAL;
            let lastCheck = Date.now();
            let timer     = null;
            let stopped   = false;
            // Screen readers hear about new replies here; the banner itself is a sticky button, which a live
            // wrapper would un-stick. Created before any text lands in it, so the first change is announced.
            const live = document.createElement( 'p' );
            live.className = 'jt-sr-only';
            live.setAttribute( 'role', 'status' );
            repliesSection.appendChild( live );

            const schedule = () => {
                clearTimeout( timer );
                // Paused while hidden; the visibilitychange handler resumes it. Stopped once the topic is left.
                if ( stopped || document.hidden ) return;
                timer = setTimeout( poll, interval );
            };

            const poll = async () => {
                try {
                    const since = new Date( lastCheck ).toISOString();
                    const response = await window.jetonomyRest.restFetch(
                        `/updates?scope=post&id=${ state.currentPostId }&since=${ encodeURIComponent( since ) }`
                    );
                    if ( response.ok ) {
                        const data = response.data || {};
                        const newReplies = ( data.data || [] ).length;

                        if ( newReplies > 0 ) {
                            let banner = document.querySelector( '.jt-new-replies-banner' );
                            if ( ! banner ) {
                                banner = document.createElement( 'button' );
                                banner.type = 'button';
                                banner.className = 'jt-new-replies-banner jt-btn-fill';
                                banner.addEventListener( 'click', () => {
                                    window.location.reload();
                                } );
                                repliesSection.appendChild( banner );
                            }
                            banner.textContent = state.replyNoun
                                ? ( state.i18n?.newRepliesRenamed || 'New replies. Click to refresh.' )
                                // jt-terms-ok: only reached when the reply noun is not renamed (full plural forms).
                                : /* translators: %s: number of new replies. */ _n( '%s new reply. Click to refresh.', '%s new replies. Click to refresh.', newReplies, 'jetonomy' ).replace( '%s', String( newReplies ) );
                            live.textContent = banner.textContent;
                            interval = MIN_INTERVAL;                      // activity -> fast again
                        } else {
                            interval = Math.min( interval * 2, MAX_INTERVAL ); // idle -> back off
                        }
                        lastCheck = Date.now();
                    } else if ( [ 401, 403, 404, 410 ].includes( response.status ) ) {
                        return; // Topic deleted or access lost while open: stop asking.
                    } else {
                        interval = Math.min( interval * 2, MAX_INTERVAL );
                    }
                } catch {
                    // silent — transient network blip; keep current cadence
                }
                schedule();
            };

            const onVisibility = () => {
                clearTimeout( timer );               // pause; no work in the background
                if ( ! document.hidden && ! stopped ) {
                    interval = MIN_INTERVAL;         // resume fast + catch up now
                    poll();
                }
            };
            document.addEventListener( 'visibilitychange', onVisibility );

            schedule();

            // data-wp-init runs this as cleanup when the replies section unmounts (client-side navigation away).
            return () => {
                stopped = true;
                clearTimeout( timer );
                document.removeEventListener( 'visibilitychange', onVisibility );
            };
        },
    },
} );

// Load the app's translations before the page hydrates, so _n() above has them.
if ( window.wp?.i18n?.setLocaleData && state.localeData ) {
    window.wp.i18n.setLocaleData( state.localeData, 'jetonomy' );
}

/* ── Link Preview Cards ──
   Renders a LinkedIn / Twitter / Facebook style rich card beneath any standalone
   link inside .jt-post-body / .jt-reply-body. Response shape comes from
   GET /jetonomy/v1/link-preview (Jetonomy\Services\Links\Preview_Data) so the
   same endpoint drives the native mobile app. */
( function() {
    const MAX_PER_CONTAINER = 3;
    const DESC_MAX          = 200;
    // Embed HTML comes from the REST response, which is kses-sanitised on the
    // server (see OEmbed_Provider::sanitize_embed — iframe/blockquote/p/a/br
    // only, no script, no on* attrs). We further restrict to this tag allowlist
    // client-side as a belt-and-braces measure before attaching to the DOM.
    const EMBED_ALLOWED_TAGS = new Set( [ 'IFRAME', 'BLOCKQUOTE', 'P', 'A', 'BR' ] );

    function shouldPreview( a ) {
        if ( ! a.parentElement || a.parentElement.tagName !== 'P' ) return false;
        if ( a.parentElement.children.length !== 1 )                return false;
        if ( a.classList.contains( 'jt-mention' ) )                 return false;
        if ( a.classList.contains( 'jt-tag-link' ) )                return false;
        if ( a.closest( '.jt-link-preview' ) )                      return false;
        const href = a.getAttribute( 'href' ) || '';
        if ( ! /^https?:\/\//i.test( href ) )                       return false;
        const text = ( a.textContent || '' ).trim();
        return /^https?:\/\//i.test( text );
    }

    function fetchPreview( href ) {
        return window.jetonomyRest.restFetch( '/link-preview?url=' + encodeURIComponent( href ), {
            headers: { 'Accept': 'application/json' },
        } ).then( r => r.ok ? r.data : null );
    }

    function el( tag, cls, text ) {
        const node = document.createElement( tag );
        if ( cls ) node.className = cls;
        if ( text !== undefined && text !== null && text !== '' ) node.textContent = text;
        return node;
    }

    function renderCard( data, href ) {
        const card = el( 'a', 'jt-link-preview' );
        card.href = href;
        card.target = '_blank';
        card.rel = 'noopener noreferrer';
        card.setAttribute( 'data-provider', data.provider || 'generic' );

        if ( data.image ) {
            const media = el( 'div', 'jt-link-preview-media' );
            const img = new Image();
            img.src = data.image;
            img.alt = data.image_alt || '';
            img.loading = 'lazy';
            img.decoding = 'async';
            img.className = 'jt-link-preview-img';
            img.onerror = function() { media.remove(); card.classList.add( 'jt-link-preview--no-media' ); };
            media.appendChild( img );
            card.appendChild( media );
        } else {
            card.classList.add( 'jt-link-preview--no-media' );
        }

        const body = el( 'div', 'jt-link-preview-body' );

        const meta = el( 'div', 'jt-link-preview-meta' );
        if ( data.favicon ) {
            const fav = new Image();
            fav.src = data.favicon;
            fav.alt = '';
            fav.loading = 'lazy';
            fav.className = 'jt-link-preview-favicon';
            fav.onerror = function() { fav.remove(); };
            meta.appendChild( fav );
        }
        meta.appendChild( el( 'span', 'jt-link-preview-domain', data.site_name || data.domain ) );
        body.appendChild( meta );

        // dir="auto": a page in Arabic or Hebrew lays out right to left even
        // inside a left-to-right post, and the reverse.
        if ( data.title ) {
            const title = el( 'strong', 'jt-link-preview-title', data.title );
            title.dir = 'auto';
            body.appendChild( title );
        }
        if ( data.description ) {
            const desc = data.description.length > DESC_MAX
                ? data.description.slice( 0, DESC_MAX ).trim() + '…'
                : data.description;
            const descEl = el( 'p', 'jt-link-preview-desc', desc );
            descEl.dir = 'auto';
            body.appendChild( descEl );
        }
        if ( data.author || data.published_at ) {
            const foot = el( 'div', 'jt-link-preview-foot' );
            if ( data.author ) foot.appendChild( el( 'span', 'jt-link-preview-author', data.author ) );
            if ( data.published_at ) {
                const d = new Date( data.published_at );
                if ( ! isNaN( d.getTime() ) ) {
                    foot.appendChild( el( 'time', 'jt-link-preview-date', d.toLocaleDateString() ) );
                }
            }
            body.appendChild( foot );
        }

        card.appendChild( body );
        return card;
    }

    function renderEmbed( data ) {
        // Parse the server-sanitised embed HTML into an isolated DOMParser
        // document, then copy over only allowlisted elements. This defends
        // against the hypothetical case where the server allowlist was loosened
        // without updating the client.
        const wrap = document.createElement( 'div' );
        wrap.className = 'jt-link-embed';
        wrap.setAttribute( 'data-provider', data.provider || 'generic' );

        const parsed = new DOMParser().parseFromString( data.embed_html || '', 'text/html' );
        parsed.body.querySelectorAll( '*' ).forEach( function( node ) {
            if ( ! EMBED_ALLOWED_TAGS.has( node.tagName ) ) node.remove();
        } );
        Array.from( parsed.body.childNodes ).forEach( function( node ) {
            wrap.appendChild( node );
        } );
        return wrap;
    }

    // Mirror of jetonomy_maybe_enqueue_embed_scripts() for the client-side
    // insertion path — when we inject a TikTok/Instagram/Twitter blockquote
    // after page load, we still need the provider hydration script to run.
    // Each provider is loaded once per document; rescan calls are safe to
    // repeat and cheap after the first.
    const EMBED_SCRIPT_SOURCES = {
        tiktok:    'https://www.tiktok.com/embed.js',
        instagram: 'https://www.instagram.com/embed.js',
        twitter:   'https://platform.twitter.com/widgets.js',
        facebook:  'https://connect.facebook.net/en_US/sdk.js#xfbml=1&version=v19.0',
    };
    const loadedEmbedScripts = new Set();

    function ensureEmbedScript( provider ) {
        if ( ! EMBED_SCRIPT_SOURCES[ provider ] ) return Promise.resolve();
        if ( loadedEmbedScripts.has( provider ) ) return Promise.resolve();
        loadedEmbedScripts.add( provider );
        return new Promise( function( resolve ) {
            const s = document.createElement( 'script' );
            s.async = true;
            s.src = EMBED_SCRIPT_SOURCES[ provider ];
            s.onload = s.onerror = resolve;
            document.body.appendChild( s );
        } );
    }

    function rescanEmbed( provider ) {
        if ( provider === 'instagram' && window.instgrm && window.instgrm.Embeds ) {
            window.instgrm.Embeds.process();
        } else if ( provider === 'twitter' && window.twttr && window.twttr.widgets ) {
            window.twttr.widgets.load();
        } else if ( provider === 'facebook' && window.FB && window.FB.XFBML ) {
            window.FB.XFBML.parse();
        }
        // TikTok's embed.js auto-rescans; nothing to call.
    }

    document.addEventListener( 'DOMContentLoaded', function() {
        document.querySelectorAll( '.jt-post-body, .jt-reply-body' ).forEach( function( body ) {
            const candidates = Array.from( body.querySelectorAll( 'p > a' ) )
                .filter( shouldPreview )
                .slice( 0, MAX_PER_CONTAINER );
            candidates.forEach( function( a ) {
                const href = a.getAttribute( 'href' );
                fetchPreview( href ).then( function( data ) {
                    if ( ! data ) return;
                    if ( data.embed_html ) {
                        a.parentElement.insertAdjacentElement( 'afterend', renderEmbed( data ) );
                        ensureEmbedScript( data.provider ).then( function() {
                            rescanEmbed( data.provider );
                        } );
                        return;
                    }
                    if ( ! data.title && ! data.description && ! data.image ) return;
                    a.parentElement.insertAdjacentElement( 'afterend', renderCard( data, href ) );
                } ).catch( function() { /* preview is best-effort */ } );
            } );
        } );

        // ── Similar Topics — debounced FULLTEXT search on new-post title ──
        const titleInput = document.getElementById( 'jt-post-title' );
        const similarPanel = document.getElementById( 'jt-similar-topics' );
        const similarResults = document.getElementById( 'jt-similar-results' );
        const allSpacesCheck = document.getElementById( 'jt-similar-all-spaces' );

        if ( titleInput && similarPanel && similarResults ) {
            let debounceTimer = null;
            const spaceId = titleInput.dataset.spaceId;
            // Derive community base from breadcrumb or form context.
            const formEl = document.getElementById( 'jt-new-post-form' );
            const ctxData = formEl ? JSON.parse( formEl.dataset.wpContext || '{}' ) : {};
            const spaceSlug = ctxData.spaceSlug || '';
            const SIMILAR_COMMUNITY = ( document.querySelector( '.jt-crumb a' )?.getAttribute( 'href' ) || '/community/' ).replace( /\/$/, '' );

            function buildSimilarItem( p ) {
                const spaceName = p.space_title || p.space_slug || '';
                const replies = p.reply_count || 0;
                const href = SIMILAR_COMMUNITY + '/s/' + ( p.space_slug || '' ) + '/t/' + ( p.slug || p.post_slug || '' ) + '/';

                const a = document.createElement( 'a' );
                a.href = href;
                a.className = 'jt-similar-item';
                a.target = '_blank';
                a.rel = 'noopener';

                const titleSpan = document.createElement( 'span' );
                titleSpan.className = 'jt-similar-title';
                titleSpan.textContent = p.title || '';
                a.appendChild( titleSpan );

                const metaSpan = document.createElement( 'span' );
                metaSpan.className = 'jt-similar-meta';
                metaSpan.textContent = ( spaceName ? spaceName + ' \u00b7 ' : '' ) + replies + ' ' + ( replies === 1 ? 'reply' : 'replies' );
                a.appendChild( metaSpan );

                return a;
            }

            function searchSimilar() {
                const q = titleInput.value.trim();
                if ( q.length < 4 ) {
                    similarPanel.hidden = true;
                    similarResults.textContent = '';
                    return;
                }

                const useAllSpaces = allSpacesCheck && allSpacesCheck.checked;
                let path = '/search?q=' + encodeURIComponent( q ) + '&type=post&match=any';
                if ( ! useAllSpaces && spaceId ) {
                    path += '&space_id=' + spaceId;
                }

                window.jetonomyRest.restFetch( path )
                    .then( function( r ) { return r.data || {}; } )
                    .then( function( res ) {
                        const posts = res.data || [];
                        similarResults.textContent = '';

                        if ( ! posts.length ) {
                            similarPanel.hidden = true;
                            return;
                        }

                        posts.slice( 0, 5 ).forEach( function( p ) {
                            similarResults.appendChild( buildSimilarItem( p ) );
                        } );
                        similarPanel.hidden = false;
                    } )
                    .catch( function() {} );
            }

            titleInput.addEventListener( 'input', function() {
                clearTimeout( debounceTimer );
                debounceTimer = setTimeout( searchSimilar, 400 );
            } );

            if ( allSpacesCheck ) {
                allSpacesCheck.addEventListener( 'change', searchSimilar );
            }
        }
    } );
} )();

/**
 * Avatar image-error fallback.
 *
 * templates/partials/avatar.php renders every avatar <img> with a hidden
 * sibling `.jt-avatar-fallback` initials span. When the image URL is dead
 * (deleted upload, stale CDN entry) the browser fires `error` on the img -
 * Firefox then paints the alt text as a broken-image placeholder where the
 * required behaviour is initials. Swap the pair here, centrally, instead of
 * per-tag inline handlers (the frontend standard bans inline scripts).
 *
 * `error` does not bubble but IS observable in the capture phase, so one
 * document-level listener covers every avatar - including lazy-loaded ones
 * and everything swapped in by client-side navigation. The sweep() pass
 * covers images that had already failed before this script ran (cached 404s
 * resolve synchronously) and re-runs on `jetonomy:navigated` per the
 * client-nav re-init contract.
 */
( function () {
    function fallback( img ) {
        // A space card's cover that fails to load: drop the strip, not a broken glyph.
        const cover = img.parentElement && img.parentElement.classList.contains( 'jt-space-card-cover' ) ? img.parentElement : null;
        if ( cover ) {
            cover.hidden = true;
            return;
        }
        if ( ! img.classList || ! img.classList.contains( 'jt-avatar' ) ) return;
        const next = img.nextElementSibling;
        if ( ! next || ! next.classList.contains( 'jt-avatar-fallback' ) ) return;
        img.hidden = true;
        next.hidden = false;
    }

    document.addEventListener( 'error', function ( e ) {
        if ( e.target && e.target.tagName === 'IMG' ) fallback( e.target );
    }, true );

    function sweep() {
        document.querySelectorAll( 'img.jt-avatar, .jt-space-card-cover img' ).forEach( function ( img ) {
            if ( img.complete && img.naturalWidth === 0 ) fallback( img );
        } );
    }

    if ( document.readyState === 'loading' ) {
        document.addEventListener( 'DOMContentLoaded', sweep );
    } else {
        sweep();
    }
    document.addEventListener( 'jetonomy:navigated', sweep );
} )();

/**
 * Prism re-highlight on client-side navigation.
 *
 * Prism auto-runs only on DOMContentLoaded, so a topic reached through the
 * iAPI router would render un-highlighted even with the library present.
 * Bare `<pre><code>` blocks (the composer emits no language tag) get
 * `language-none` so Prism's theme styling applies without guessing a
 * grammar; authored `language-*` classes highlight fully via the
 * autoloader.
 */
( function () {
    function highlight() {
        if ( ! window.Prism || typeof window.Prism.highlightAll !== 'function' ) return;
        document.querySelectorAll( '.jt-post-body pre > code:not([class*="language-"]), .jt-reply-body pre > code:not([class*="language-"])' ).forEach( function ( code ) {
            code.classList.add( 'language-none' );
        } );
        window.Prism.highlightAll();
    }

    if ( document.readyState === 'loading' ) {
        document.addEventListener( 'DOMContentLoaded', highlight );
    } else {
        highlight();
    }
    document.addEventListener( 'jetonomy:navigated', highlight );
} )();

/**
 * #reply intent: the r keyboard shortcut (and any deep link) lands on a
 * topic with location.hash === '#reply' - focus the composer so "opens a
 * reply" is literally true. Re-checked after client-side
 * navigation per the re-init contract.
 */
( function () {
    // After "Delete my account" the page reloads on #account-deletion: show the date notice and its Cancel, and move
    // focus there so a screen reader announces it.
    function focusDeletionNotice() {
        if ( window.location.hash !== '#account-deletion' ) return;
        var notice = document.getElementById( 'account-deletion' );
        if ( ! notice ) return;
        notice.setAttribute( 'tabindex', '-1' );
        notice.scrollIntoView( { block: 'start' } );
        notice.focus( { preventScroll: true } );
    }
    if ( document.readyState === 'loading' ) {
        document.addEventListener( 'DOMContentLoaded', focusDeletionNotice );
    } else {
        focusDeletionNotice();
    }
} )();

( function () {
    function focusComposer() {
        if ( window.location.hash !== '#reply' ) return;
        var body = document.querySelector( '.jt-editor-body' );
        if ( body ) {
            body.scrollIntoView( { block: 'center' } );
            body.focus();
        }
    }
    if ( document.readyState === 'loading' ) {
        document.addEventListener( 'DOMContentLoaded', focusComposer );
    } else {
        focusComposer();
    }
    document.addEventListener( 'jetonomy:navigated', focusComposer );
    window.addEventListener( 'hashchange', focusComposer );
} )();

/**
 * Topic view beacon. The one place a topic view is counted.
 *
 * The topic page response does no counting and sets no cookie, so a page cache
 * can store it - and a cached hit never runs PHP, so the count has to come from
 * the browser. Once per browser session per topic (sessionStorage, no cookie),
 * POST /posts/{id}/view; the server adds its own per-IP window against replays.
 * Guests send no nonce (a cached page's nonce is stale by design); a logged-in
 * member's page is never cached, so its nonce is fresh and identifies them,
 * which private-space topics need. Re-runs on `jetonomy:navigated` so a topic
 * reached by client-side navigation counts too.
 */
( function () {
    function countView() {
        const el = document.querySelector( '[data-jt-view-post]' );
        const id = el ? parseInt( el.getAttribute( 'data-jt-view-post' ), 10 ) : 0;
        if ( ! id || ! window.jetonomyRest ) return;
        const key = 'jetonomy_view_' + id;
        try {
            if ( window.sessionStorage.getItem( key ) ) return;
            window.sessionStorage.setItem( key, '1' );
        } catch ( e ) {
            // Storage blocked: count anyway; the server window still dedupes.
        }
        window.jetonomyRest.restFetch( '/posts/' + id + '/view', {
            method: 'POST',
            nonce: document.body.classList.contains( 'logged-in' ),
        } );
    }

    if ( document.readyState === 'loading' ) {
        document.addEventListener( 'DOMContentLoaded', countView );
    } else {
        countView();
    }
    document.addEventListener( 'jetonomy:navigated', countView );
} )();
