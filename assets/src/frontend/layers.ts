/**
 * The things that appear part-way through and ask something of the listener.
 *
 * Its own chunk, loaded only by a player that actually carries one — most do
 * not, and a call to action nobody configured should not cost anything.
 *
 * Not video-only. The markup is rendered by the server and merely hidden, so
 * the layer exists in the page for anything that reads pages rather than runs
 * them; all this file does is decide when to stop hiding it.
 */

import type { PlayerConfig, PlayerMedia, RuntimeData } from './types';

/** How long the thank-you stays up before the gate lets go. */
const THANKS_MS = 1600;

/** Layers a visitor has already dealt with, so they are not shown twice. */
const SEEN_KEY = 'imagina-player-layers';

/**
 * Every moment the answer could change.
 *
 * `timeupdate` is the one that reports progress, and for a long time it was the
 * only one bound — so a layer could not appear until playback had started, and
 * "a bar that is simply there" was not expressible at all.
 */
const EVENTS = [
	'loadedmetadata',
	'durationchange',
	'timeupdate',
	'seeked',
	'play',
	'pause',
	'ended',
] as const;

interface LayerHost {
	root: HTMLElement;
	/* Not an element: a call to action at 60% has to work on a YouTube video
	   too, and that is driven through a stand-in rather than an element. */
	media: PlayerMedia;
	config: PlayerConfig;
	runtime: RuntimeData;
}

/** The kinds that stop playback: they are asking a question. */
const INTERRUPTING = [ 'cta', 'email' ];

interface LayerSpec {
	type: string;
	at: number;
	/** Where it goes away again, as a percentage. Zero means it stays. */
	until: number;
	skip: boolean;
	list: string;
}

export class LayerStack {
	private readonly host: LayerHost;

	private readonly elements: HTMLElement[];

	private readonly specs: LayerSpec[];

	/** Indexes already shown, so a rewind does not show them all over again. */
	private readonly shown = new Set< number >();

	/**
	 * Layers the visitor has dealt with on this page, by name.
	 *
	 * Beside what the browser keeps, not instead of it: where the browser
	 * keeps nothing — storage blocked, a strict private window — a gate that
	 * had just been answered was put back on the next tick, without its form,
	 * over a video that could no longer be played.
	 */
	private readonly answered = new Set< string >();

	private readonly cleanup: Array< () => void > = [];

	/** Whether this player has been played this visit. */
	private engaged = false;

	private destroyed = false;

	private thanksTimer = 0;

	/** What had the keyboard when a question took it, to give it back to. */
	private before: HTMLElement | null = null;

	constructor( host: LayerHost ) {
		this.host = host;
		this.specs = ( host.config.layers ?? [] ) as LayerSpec[];

		/*
		 * Matched by the index the server wrote on each element, not by the
		 * order they appear in the document. A bar sits below the picture and
		 * the rest sit over it, so the two orders are no longer the same — and
		 * lining them up by document order does not fail loudly, it shows the
		 * wrong layer at the wrong moment.
		 */
		this.elements = [];

		host.root
			.querySelectorAll< HTMLElement >( '.imgp__layer' )
			.forEach( ( element ) => {
				const index = Number( element.dataset.layerIndex ?? -1 );

				if ( index >= 0 ) {
					this.elements[ index ] = element;
				}
			} );

		this.bindDismiss();
		this.bindForms();
		this.bindHotspots();

		const watch = (): void => this.check();

		/*
		 * Not `timeupdate` alone.
		 *
		 * That fires only while something is playing, so nothing could be on
		 * screen before the visitor pressed play — which makes a standing offer
		 * impossible to express. An action bar in both of the players this one
		 * is measured against is simply there; here it was invisible until
		 * playback started, and then it appeared on top of the controls.
		 *
		 * `durationchange` and `loadedmetadata` are when the length becomes
		 * known, which is the first moment a percentage means anything.
		 */
		for ( const event of EVENTS ) {
			this.host.media.addEventListener( event, watch );
		}

		const engage = (): void => {
			this.engaged = true;
		};

		/*
		 * A gate that cannot be skipped holds until it is answered, whatever
		 * was pressed to get past it: beside audio the play button is right
		 * there above the question, and a keyboard has play on a key.
		 */
		const held = (): void => {
			const index = this.elements.findIndex(
				( layer, i ) =>
					layer &&
					! layer.hidden &&
					'email' === this.specs[ i ]?.type &&
					! this.specs[ i ]?.skip
			);

			if ( index >= 0 ) {
				this.host.media.pause();
				this.elements[ index ]
					.querySelector< HTMLElement >( 'input' )
					?.focus( { preventScroll: true } );
			}
		};

		this.host.media.addEventListener( 'play', held );
		this.cleanup.push( () =>
			this.host.media.removeEventListener( 'play', held )
		);

		this.host.media.addEventListener( 'play', engage );
		this.cleanup.push( () =>
			this.host.media.removeEventListener( 'play', engage )
		);

		this.cleanup.push( () => {
			for ( const event of EVENTS ) {
				this.host.media.removeEventListener( event, watch );
			}
		} );

		// And once now, for a bar that starts at zero on a player nobody has
		// touched yet.
		this.check();
	}

	destroy(): void {
		this.destroyed = true;
		window.clearTimeout( this.thanksTimer );

		for ( const off of this.cleanup ) {
			off();
		}

		this.cleanup.length = 0;
	}

	/**
	 * Has playback reached any layer's moment?
	 *
	 * On `timeupdate`, which fires four times a second — cheap enough, and the
	 * only event that reports progress. A layer at 100% is triggered by `ended`
	 * rather than by the clock, because a track almost never reports a current
	 * time exactly equal to its duration.
	 */
	private check(): void {
		const duration = this.host.media.duration;
		const known = Number.isFinite( duration ) && duration > 0;

		/*
		 * A percentage of an unknown length is not a number, but zero per cent
		 * of anything is the beginning — so a layer set to appear at the start
		 * is due before the file has said how long it is. That is the whole of
		 * "a bar that is simply there".
		 */
		const percent = known
			? ( this.host.media.currentTime / duration ) * 100
			: 0;

		const finished = this.host.media.ended;

		this.specs.forEach( ( spec, index ) => {
			const element = this.elements[ index ];

			if ( ! element || this.dismissed( index ) ) {
				return;
			}

			/*
			 * A layer at the end waits for `ended` rather than for the clock: a
			 * track almost never reports a current time exactly equal to its
			 * duration.
			 */
			let due = spec.at >= 100 ? finished : percent >= spec.at;

			if ( spec.at > 0 && ! known ) {
				due = false;
			}

			/*
			 * And whether it is past. `until` is zero for anything meant to
			 * stay — every call to action at the end, and a bar somebody wants
			 * up for the rest of the video.
			 */
			const past = spec.until > 0 && known && percent >= spec.until;

			if ( due && ! past ) {
				if ( ! this.shown.has( index ) ) {
					this.show( index, spec );
				}

				return;
			}

			/*
			 * Outside its window. Hidden again rather than left up, and without
			 * being remembered as dismissed — the visitor did not dismiss it,
			 * its moment passed, and rewinding past it should bring it back.
			 *
			 * Only for a layer that was given an end. One without stays once it
			 * has appeared, and that is not a detail: "rewind when it ends" is
			 * the default, so the player seeks back to the beginning the moment
			 * a call to action at 100% is due. Treating that as "no longer due"
			 * made the thing appear and vanish in the same frame.
			 */
			if ( spec.until > 0 && this.shown.has( index ) ) {
				this.shown.delete( index );
				this.conceal( index );
			}
		} );
	}

	private show( index: number, spec: LayerSpec ): void {
		const element = this.elements[ index ];

		if ( ! element ) {
			return;
		}

		this.shown.add( index );
		element.hidden = false;
		this.host.root.classList.add( 'has-layer' );

		// A bar and a decoration sit alongside playback; a call to action and
		// a gate are asking a question, so they stop it. Nothing resumes on
		// its own afterwards: the person chose to stop reading, and starting
		// the video under them would be rude.
		if ( INTERRUPTING.includes( spec.type ) ) {
			this.host.media.pause();
			this.guard();

			/*
			 * Focus moves to the question only when the person is already
			 * here: playing, or with focus inside the player. A gate set at
			 * the very start used to take focus as the page loaded — and the
			 * browser scrolled the page down to it.
			 */
			const active = this.host.root.ownerDocument
				.activeElement as HTMLElement | null;

			if ( this.engaged || this.host.root.contains( active ) ) {
				// One question after another: the first one's is kept.
				this.before = this.before?.isConnected ? this.before : active;
				element
					.querySelector< HTMLElement >(
						'input, a.imgp__layer-button, button'
					)
					?.focus( { preventScroll: true } );
			}
		}
	}

	/**
	 * Taken away because the visitor asked, which is remembered.
	 * @param index
	 */
	private hide( index: number ): void {
		this.shown.delete( index );
		this.remember( index );
		this.conceal( index );
	}

	/**
	 * Taken away because its moment has passed, which is not.
	 * @param index
	 */
	private conceal( index: number ): void {
		const element = this.elements[ index ];

		if ( ! element ) {
			return;
		}

		const had = element.contains( element.ownerDocument.activeElement );

		element.hidden = true;

		if ( this.elements.every( ( layer ) => ! layer || layer.hidden ) ) {
			this.host.root.classList.remove( 'has-layer' );
		}

		this.guard();

		if ( had ) {
			this.giveBack();
		}
	}

	/**
	 * While a question covers the picture, what is behind it is out of reach.
	 *
	 * It was hidden only from the eye: Tab went on through the play button,
	 * the seek bar and the transcript underneath, and any of them started the
	 * video behind the question that had stopped it. Beside audio nothing is
	 * covered, so nothing is taken away.
	 */
	private guard(): void {
		const root = this.host.root;
		const asking = this.elements.some(
			( layer, index ) =>
				layer &&
				! layer.hidden &&
				INTERRUPTING.includes( this.specs[ index ]?.type )
		);

		root.classList.toggle( 'has-modal-layer', asking );

		if ( root.classList.contains( 'imgp--video' ) ) {
			root.querySelectorAll< HTMLElement >(
				'.imgp__bigplay, .imgp__chrome, .imgp__top, .imgp__transcript'
			).forEach( ( part ) => {
				part.inert = asking;
			} );
		}
	}

	/**
	 * Put the keyboard back where it was before the question.
	 *
	 * What has focus and is hidden loses it to the top of the page, and a
	 * keyboard or a screen reader starts the whole page again. The play
	 * button, when where it was is gone.
	 */
	private giveBack(): void {
		const before = this.before;

		this.before = null;

		(
			( before?.isConnected &&
			before.getClientRects().length &&
			before !== before.ownerDocument.body
				? before
				: null ) ??
			this.host.root.querySelector< HTMLElement >(
				'.imgp__bigplay, .imgp__play'
			)
		)?.focus( { preventScroll: true } );
	}

	private bindDismiss(): void {
		this.elements.forEach( ( element, index ) => {
			const close =
				element.querySelector< HTMLButtonElement >(
					'.imgp__layer-close'
				);

			if ( ! close ) {
				return;
			}

			const dismiss = (): void => this.hide( index );

			close.addEventListener( 'click', dismiss );
			this.cleanup.push( () =>
				close.removeEventListener( 'click', dismiss )
			);
		} );

		// Escape closes whatever is open, which is what a person expects of
		// anything that covers the thing they were doing.
		const escape = ( event: KeyboardEvent ): void => {
			if ( 'Escape' !== event.key ) {
				return;
			}

			this.elements.forEach( ( element, index ) => {
				if ( ! element.hidden && this.specs[ index ]?.skip ) {
					this.hide( index );
				}
			} );
		};

		this.host.root.addEventListener( 'keydown', escape );
		this.cleanup.push( () =>
			this.host.root.removeEventListener( 'keydown', escape )
		);
	}

	/**
	 * A spot with nowhere to go opens its label when pressed.
	 *
	 * Hovering shows it on a desktop; a finger has no hover, so the press
	 * has to do the same, and a second press puts it away.
	 */
	private bindHotspots(): void {
		this.elements.forEach( ( element ) => {
			const spot = element.querySelector< HTMLButtonElement >(
				'button.imgp__layer-link'
			);

			if ( ! spot ) {
				return;
			}

			const toggle = (): void => {
				const open = element.classList.toggle( 'is-open' );

				spot.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
			};

			spot.addEventListener( 'click', toggle );
			this.cleanup.push( () =>
				spot.removeEventListener( 'click', toggle )
			);
		} );
	}

	private bindForms(): void {
		this.elements.forEach( ( element, index ) => {
			const form =
				element.querySelector< HTMLFormElement >( '.imgp__layer-form' );

			if ( ! form ) {
				return;
			}

			const submit = ( event: Event ): void => {
				event.preventDefault();
				void this.send( form, element, index );
			};

			// Being put right: what was wrong with it is no longer said.
			const mend = (): void => {
				form
					.querySelector( '[aria-invalid]' )
					?.removeAttribute( 'aria-invalid' );
				element.querySelector( '.imgp__layer-error' )?.remove();
			};

			form.addEventListener( 'submit', submit );
			form.addEventListener( 'input', mend );
			this.cleanup.push( () => {
				form.removeEventListener( 'submit', submit );
				form.removeEventListener( 'input', mend );
			} );
		} );
	}

	private async send(
		form: HTMLFormElement,
		element: HTMLElement,
		index: number
	): Promise< void > {
		const email = form.querySelector< HTMLInputElement >(
			'input[type="email"]'
		);

		if ( ! email ) {
			return;
		}

		const { i18n } = this.host.runtime;
		const typed = email.value.trim();

		// Checked here as well as on the server, because a person who mistypes
		// their address should hear about it from the field they typed it into,
		// not from a round trip.
		if ( ! typed || ! email.checkValidity() ) {
			this.fail(
				element,
				typed
					? i18n.emailWrong ??
							'That does not look like an email address.'
					: i18n.emailMissing ?? 'Write your email address first.',
				email
			);
			// Where the message has just been brought into sight.
			email.focus( { preventScroll: true } );

			return;
		}

		const button = form.querySelector< HTMLButtonElement >(
			'button[type="submit"]'
		);
		const had = element.contains( element.ownerDocument.activeElement );

		// Pressed again after an answer that did not arrive.
		element.querySelector( '.imgp__layer-error' )?.remove();

		if ( button ) {
			button.disabled = true;
		}

		// Not sent: said so, and the keyboard back on the button.
		const failed = ( message: string ): void => {
			this.fail( element, message );

			if ( button ) {
				button.disabled = false;

				if ( had ) {
					button.focus();
				}
			}
		};

		try {
			const response = await window.fetch(
				this.host.runtime.restUrl + '/lead',
				{
					method: 'POST',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify( {
						email: typed,
						list: this.specs[ index ]?.list ?? '',
						// The honeypot, sent as the server rendered it: empty
						// from a person, filled by anything that fills forms.
						website:
							form.querySelector< HTMLInputElement >(
								'input[name="website"]'
							)?.value ?? '',
						source: this.host.config.protectedId || 0,
						at: Math.round( this.host.media.currentTime ),
					} ),
				}
			);

			if ( ! response.ok ) {
				const body = ( await response
					.json()
					.catch( () => ( {} ) ) ) as {
					message?: string;
				};

				failed( body.message ?? '' );

				return;
			}
		} catch {
			failed( '' );

			return;
		}

		// For the site's own scripts. That it happened, and not whose.
		this.host.root.dispatchEvent(
			new CustomEvent( 'imagina:lead', {
				bubbles: true,
				detail: { list: this.specs[ index ]?.list ?? '' },
			} )
		);

		form.hidden = true;
		element.querySelector< HTMLElement >( '.imgp__layer-fine' )?.remove();

		const thanks = element.querySelector< HTMLElement >(
			'.imgp__layer-thanks'
		);

		if ( thanks ) {
			thanks.hidden = false;

			// Read out, and the keyboard kept inside: it was on the button
			// that has just been put away.
			if ( had ) {
				thanks.tabIndex = -1;
				thanks.focus( { preventScroll: true } );
			}
		}

		// The gate lets go by itself once the thank-you has been read, and the
		// video picks up where it stopped. Making someone find a close button
		// after they have just given you their address is a poor thank-you.
		this.thanksTimer = window.setTimeout( () => {
			// Taken off the page meanwhile: nothing to start.
			if ( this.destroyed ) {
				return;
			}

			this.hide( index );
			void this.host.media.play().catch( () => undefined );
		}, THANKS_MS );
	}

	/**
	 * Say what went wrong, beside the field it went wrong in.
	 * @param element The layer.
	 * @param message What to say; empty for the general case.
	 * @param field   The field it is about, when it is about one.
	 */
	private fail(
		element: HTMLElement,
		message: string,
		field?: HTMLInputElement
	): void {
		let error =
			element.querySelector< HTMLElement >( '.imgp__layer-error' );

		if ( ! error ) {
			error = element.ownerDocument.createElement( 'p' );
			error.className = 'imgp__layer-error';
			error.id = `${ field?.id ?? this.host.config.id }-error`;
			// Announced rather than only shown: someone who cannot see the field
			// turn red still needs to be told what went wrong.
			error.setAttribute( 'role', 'alert' );

			// Under what it is about, before the small print: on a phone the
			// picture is not tall enough to show both.
			const form = element.querySelector( '.imgp__layer-form' );

			if ( form ) {
				form.after( error );
			} else {
				element
					.querySelector( '.imgp__layer-body' )
					?.appendChild( error );
			}
		}

		field?.setAttribute( 'aria-invalid', 'true' );
		field?.setAttribute( 'aria-describedby', error.id );

		error.textContent =
			message ||
			this.host.runtime.i18n.layerFailed ||
			'That could not be sent. Please try again.';

		if ( element.scrollHeight > element.clientHeight ) {
			error.scrollIntoView( { block: 'nearest' } );
		}
	}

	/**
	 * Layers a visitor has already answered or dismissed.
	 *
	 * Per player and per layer, kept in the browser: showing the same gate to
	 * the same person on every visit is how a conversion tool becomes a reason
	 * to leave.
	 * @param index
	 */
	private dismissed( index: number ): boolean {
		if ( this.answered.has( this.key( index ) ) ) {
			return true;
		}

		try {
			const seen = JSON.parse(
				window.localStorage.getItem( SEEN_KEY ) ?? '{}'
			) as Record< string, boolean >;

			return true === seen[ this.key( index ) ];
		} catch {
			return false;
		}
	}

	private remember( index: number ): void {
		this.answered.add( this.key( index ) );

		try {
			const seen = JSON.parse(
				window.localStorage.getItem( SEEN_KEY ) ?? '{}'
			) as Record< string, boolean >;

			seen[ this.key( index ) ] = true;
			window.localStorage.setItem( SEEN_KEY, JSON.stringify( seen ) );
		} catch {
			// Storage off. The layer shows again on the next page, which is a
			// smaller problem than not working at all.
		}
	}

	/**
	 * A name for this layer that is the same on the next page load.
	 *
	 * It used to be the player's DOM id, and that is minted fresh on every
	 * render — `imgp-1-4821` — so nothing was ever recognised as already seen.
	 * The promise in the comment above ("showing the same gate to the same
	 * person on every visit is how a conversion tool becomes a reason to
	 * leave") was not kept once, and `localStorage` filled with keys that could
	 * never match anything again.
	 *
	 * The source is what identifies the player across visits: the same video in
	 * the same place is the same offer.
	 * @param index
	 */
	private key( index: number ): string {
		// Falls back to the DOM id only when the server had no source to name
		// the player by, where forgetting is better than matching the wrong one.
		const name = this.host.config.layerKey || this.host.config.id;

		return name + ':' + index;
	}
}
