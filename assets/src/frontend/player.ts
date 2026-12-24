import { decodePeaks } from './peaks';
import type {
	MediaCapabilities,
	PlayerConfig,
	PlayerMedia,
	RuntimeData,
	Song,
	TrackChange,
	VideoConfig,
} from './types';

/** What the provider chunk hands over: a media stand-in that can be torn down. */
type ProviderStandIn = PlayerMedia & {
	capabilities: MediaCapabilities;
	destroy: () => void;
	/** Switch to another of the provider's videos inside the same frame. */
	load?: ( id: string, hash: string, play: boolean ) => void;
};
import { clamp, formatTime, rafThrottle, twice } from './utils';
import { Waveform } from './waveform';

/** What the audio button cycles through; the video chrome offers a list. */
const SPEEDS = [ 1, 1.25, 1.5, 2, 0.75 ];

/** The speed the listener last chose, for every player on the site. */
const SPEED_KEY = 'imagina-player:speed';

/** A stored position shorter than this is not worth offering to resume. */
const RESUME_WORTH = 5;

const STORAGE_PREFIX = 'imagina-player:position:';

/**
 * A refusal from `play()` that is not the file's fault.
 *
 * `AbortError` is a play interrupted by a pause or a new source a moment
 * later; `NotAllowedError` is the browser declining to start sound without a
 * gesture. Both were taken for a broken file, and the player put itself in
 * its error state over a video that was perfectly fine.
 * @param error
 */
function isBenignRefusal( error: unknown ): boolean {
	const name = ( error as { name?: string } | null )?.name ?? '';

	return 'AbortError' === name || 'NotAllowedError' === name;
}

/** How long a refreshed link must play before another refresh is allowed. */
const SOURCE_REFRESH_GRACE = 60000;

/**
 * Whether a computed colour is a light one, by its relative luminance.
 * @param color `rgb()`, `rgba()` or `color(srgb …)`, as browsers compute them.
 */
function isLight( color: string ): boolean {
	const scale = color.startsWith( 'color(' ) ? 1 : 255;
	const [ r, g, b ] = ( color.match( /[\d.]+/g ) ?? [] ).map( ( v ) => {
		const c = Number( v ) / scale;

		return c <= 0.03928 ? c / 12.92 : ( ( c + 0.055 ) / 1.055 ) ** 2.4;
	} );

	return undefined !== b && 0.2126 * r + 0.7152 * g + 0.0722 * b > 0.3;
}

/** How long the "analysing" highlight may run before it gives up visually. */
const ANALYZE_UI_TIMEOUT = 20000;

/**
 * Players registered on the page, so starting one can stop the rest.
 */
const instances = new Set< Player >();

export class Player {
	readonly root: HTMLElement;

	readonly media: PlayerMedia;

	readonly config: PlayerConfig;

	readonly runtime: RuntimeData;

	private readonly playButton: HTMLButtonElement | null;

	private readonly seek: HTMLElement | null;

	private readonly currentTimeEl: HTMLElement | null;

	private readonly totalTimeEl: HTMLElement | null;

	private readonly progressEl: HTMLElement | null;

	private readonly volumeSlider: HTMLInputElement | null;

	private readonly muteButton: HTMLButtonElement | null;

	private readonly speedButton: HTMLButtonElement | null;

	private waveform: Waveform | null = null;

	private resizeObserver: ResizeObserver | null = null;

	/** The floating behaviour, once its chunk has arrived. */
	private sticky: { destroy: () => void } | null = null;

	private scrubbing = false;

	private speedIndex = 0;

	/** Waiting for the length of the file before measuring its waveform. */
	private peaksWaiting = false;

	private sourceRefreshed = false;

	/** A fresh link being asked for: one failure is reported more than once. */
	private recovering: Promise< boolean > | null = null;

	/** Somebody asked for it to play, and nobody has asked it to stop. */
	wanted = false;

	/** What says that it did not play, while it is up. */
	private trouble: HTMLElement | null = null;

	/** Where it was when it stopped by itself. */
	private heldAt = 0;

	/** A broadcast: it has no length and no place to go back to. */
	live = false;

	/** What it is playing, when the station says. */
	song: Song | null = null;

	/** What keeps a broadcast playing, once it turns out to be one. */
	private radio: {
		lost: () => boolean;
		hold: () => boolean;
		destroy: () => void;
	} | null = null;

	/** Where on the bar was pressed before the length was known. */
	private pressedAt: number | null = null;

	private destroyed = false;

	/** Undone when the player leaves the page. */
	private readonly undo: Array< () => void > = [];

	/**
	 * The real element, when there is one. A video on YouTube has no element,
	 * so anything that needs one — full screen on the picture, picture in
	 * picture, our own subtitles — has to check rather than assume.
	 */
	readonly element: HTMLMediaElement | null;

	private readonly standIn: ProviderStandIn | null;

	/** Set once the video chunk has loaded; absent for audio, always. */
	private video: {
		destroy: () => void;
		/** True when the chrome took the click: it opened a menu instead. */
		pickSpeed?: () => boolean;
		/** True when a stream took the new address itself. */
		replaceSource?: ( url: string ) => boolean;
	} | null = null;

	/** Takes down the "resume from" offer, while it is showing. */
	private resumeHide: ( () => void ) | null = null;

	/** The signed address this file was last served at, for a refresh. */
	signedSrc = '';

	/** The position restored from memory this load, or zero. */
	private resumedAt = 0;

	/** The last whole second written to storage, so it is not written twice. */
	private lastSaved = -1;

	/** Set once the layer chunk has loaded; absent unless one was configured. */
	private layers: { destroy: () => void } | null = null;

	/**
	 * Telling the phone, the page and the site's statistics what plays, once
	 * the first play has loaded it: null while it loads, so a second play
	 * does not load it twice.
	 */
	private playing?: {
		switchTrack: () => void;
		destroy: () => void;
	} | null;

	/** Send it to a television, while there is one to send it to. */
	cast: ( () => void ) | null = null;

	/** Set by a playlist: the track before, or the one after. */
	skipTrack?: ( step: number ) => void;

	/**
	 * @param root    The player element.
	 * @param runtime Page-wide settings.
	 * @param standIn What to drive instead of an element, for a video that
	 *                lives on YouTube or Vimeo. Built by the provider chunk,
	 *                which is why it arrives from outside rather than being
	 *                looked up here.
	 */
	constructor(
		root: HTMLElement,
		runtime: RuntimeData,
		standIn?: ProviderStandIn | null
	) {
		this.root = root;
		this.runtime = runtime;
		this.config = JSON.parse(
			root.dataset.imaginaPlayer || '{}'
		) as PlayerConfig;

		const element = root.querySelector< HTMLMediaElement >(
			'audio.imgp__media, video.imgp__media'
		);

		if ( ! standIn && ! element ) {
			throw new Error( 'Imagina Player: no media element found.' );
		}

		this.standIn = standIn ?? null;
		this.element = element;
		// Kept as the server wrote it: once hls.js takes over a stream, the
		// element's own address is a blob and the link is gone from it.
		this.signedSrc = element?.getAttribute( 'src' ) ?? '';
		this.media = standIn ?? ( element as HTMLMediaElement );
		this.playButton = root.querySelector( '.imgp__play' );
		this.seek = root.querySelector( '.imgp__seek' );
		this.currentTimeEl = root.querySelector( '.imgp__time--current' );
		this.totalTimeEl = root.querySelector( '.imgp__time--total' );
		this.progressEl = root.querySelector( '.imgp__progress' );
		this.volumeSlider = root.querySelector( '.imgp__volume-slider' );
		this.muteButton = root.querySelector( '.imgp__mute' );
		this.speedButton = root.querySelector( '.imgp__speed' );

		this.enhance();
	}

	/**
	 * Listen for as long as the player lasts.
	 *
	 * A player taken out of the page and put back — a popup, a tab that
	 * empties itself — is built again on the same buttons. The old one's
	 * listeners were still on them, so every press played and paused at once.
	 * @param target
	 * @param type
	 * @param run
	 */
	listen(
		target: EventTarget | null | undefined,
		type: string,
		run: ( event: never ) => void
	): void {
		const handler = run as EventListener;

		target?.addEventListener( type, handler );
		this.onDestroy( () => target?.removeEventListener( type, handler ) );
	}

	/**
	 * Something else to undo when the player leaves the page.
	 * @param run
	 */
	onDestroy( run: () => void ): void {
		this.undo.push( run );
	}

	private enhance(): void {
		// Native controls were rendered so the player still works without this
		// script; now that it has run, the custom UI takes over.
		this.media.removeAttribute( 'controls' );
		this.root.classList.add( 'is-enhanced' );

		this.matchPage();
		this.bindMedia();
		this.bindControls();
		this.setupWaveform();

		/*
		 * A remembered position wins over the block's start time: the author
		 * chose where everybody starts, the viewer chose where they stopped,
		 * and the second is the more specific. Both used to be applied in
		 * turn, so the playhead sat at the start time while the chip said it
		 * was resuming somewhere else.
		 */
		if ( ! this.restorePosition() && this.config.startTime > 0 ) {
			this.seekTo( this.config.startTime );
		}

		this.bindPositionSaving();

		if ( this.config.sticky ) {
			void this.setupSticky();
		}

		if ( this.config.video ) {
			void this.setupVideo( this.config.video );
		}

		if ( this.config.layers?.length ) {
			void this.setupLayers();
		}

		if ( this.element && this.root.querySelector( '.imgp__transcript' ) ) {
			void this.setupReading( this.element );
		}

		if ( this.config.station ) {
			this.live = true;
			this.setupRadio();
		}

		instances.add( this );
	}

	/**
	 * The factory colours' dark set, on a dark page.
	 *
	 * Read from the text colour the player inherits rather than from the
	 * background, which is so often an image, a gradient or transparent all
	 * the way up: a theme that puts light text on its page has a dark page.
	 * Colours the author chose are written on the element and win over the
	 * class either way.
	 */
	private matchPage(): void {
		const dark = isLight( window.getComputedStyle( this.root ).color );

		for ( const node of [
			this.root,
			this.root.closest( '.imgp-playlist,.imgp-sample' ),
		] ) {
			node?.classList.toggle( 'imgp--on-dark', dark );
		}
	}

	/**
	 * Load the video chrome, and only then.
	 *
	 * A dynamic import so webpack emits it as its own file: a page with nothing
	 * but audio players never asks for it, and never pays for it. The import
	 * failing is survivable — the core player still plays the video, it just
	 * looks plain — so it is caught rather than allowed to break the page.
	 * @param config
	 */
	private async setupVideo( config: VideoConfig ): Promise< void > {
		/*
		 * A video on YouTube is not an element, and gating on `instanceof
		 * HTMLVideoElement` meant a provider video got no chrome at all — no
		 * play button, no scrub bar, nothing. What the chrome needs is a
		 * picture to draw on, which both have; what only an element can do is
		 * declared separately and checked where it is used.
		 */
		if ( ! this.standIn && ! ( this.media instanceof HTMLVideoElement ) ) {
			return;
		}

		try {
			const { VideoChrome } = await twice(
				() =>
					import( /* webpackChunkName: "imagina-video" */ './video' )
			);

			if ( this.destroyed ) {
				return;
			}

			this.video = new VideoChrome(
				{
					root: this.root,
					media: this.media,
					element: this.element as HTMLVideoElement | null,
					can: this.standIn?.capabilities ?? {
						captions: true,
						pictureInPicture: true,
						elementFullscreen: true,
					},
					i18n: this.runtime.i18n,
					toggle: () => this.toggle(),
					seekBy: ( seconds: number ) =>
						this.seekTo( this.media.currentTime + seconds ),
					seekTo: ( seconds: number ) => this.seekTo( seconds ),
					setSpeed: ( rate: number ) => this.setSpeed( rate ),
					speed: () => this.media.playbackRate || 1,
					refreshSource: () => void this.recoverSource(),
					switchSource: ( src: string, protectedId: number ) =>
						this.switchSource( src, protectedId ),
					runtime: this.runtime,
				},
				config
			);
		} catch {
			// The video plays without its chrome. The browser's own controls
			// instead of nothing to press, and the still taken off: the sound
			// used to play behind a picture nothing would ever remove.
			this.media.setAttribute( 'controls', 'controls' );
			this.root.classList.add( 'imgp--bare' );
		}
	}

	private bindMedia(): void {
		const on = ( type: string, run: () => void ): void =>
			this.listen( this.media, type, run );

		on( 'loadedmetadata', () => this.onDurationKnown() );
		on( 'durationchange', () => this.onDurationKnown() );
		// However it was changed: the button, the slider, a key, the phone.
		on( 'volumechange', () => this.syncVolumeUi() );
		on( 'timeupdate', this.onTimeUpdate );
		on( 'play', () => this.onPlay() );
		on( 'pause', () => this.onPause() );
		on( 'ended', () => this.onEnded() );
		on( 'waiting', () => this.root.classList.add( 'is-buffering' ) );
		on( 'playing', () => {
			this.clearTrouble();
			this.heldAt = 0;
		} );
		/*
		 * Not only `playing`. A YouTube video sought while paused reports
		 * buffering and then simply pauses again, and the spinner stayed on
		 * a video that was not loading anything.
		 */
		for ( const type of [ 'playing', 'pause', 'seeked', 'canplay' ] ) {
			on( type, () => this.root.classList.remove( 'is-buffering' ) );
		}
		on( 'error', () => void this.recoverSource() );

		// Back on the network: what was asked for goes on from where it
		// stopped, without being asked for again.
		this.listen( window, 'online', () => {
			if (
				this.wanted &&
				( this.trouble ||
					this.root.classList.contains( 'is-buffering' ) )
			) {
				this.retry();
			}
		} );

		if ( this.config.duration > 0 && this.totalTimeEl ) {
			this.totalTimeEl.textContent = formatTime( this.config.duration );
		}

		/*
		 * A player built after its file had already loaded — a lazily
		 * enhanced one, scrolled to after the browser fetched the metadata —
		 * never hears `loadedmetadata`, and its total stayed at "--:--".
		 */
		this.onDurationKnown();
	}

	private bindControls(): void {
		this.listen( this.playButton, 'click', () => this.toggle() );

		this.listen( this.muteButton, 'click', () => {
			this.media.muted = ! this.media.muted;
		} );

		this.listen( this.volumeSlider, 'input', () => {
			const value = Number( this.volumeSlider?.value ?? 1 );

			this.media.volume = clamp( value, 0, 1 );
			this.media.muted = value === 0;
		} );

		this.listen( this.speedButton, 'click', () => {
			// A video offers a list; pressing through five speeds to reach
			// the one before is fine for a button in an audio bar and not for
			// a picture somebody is watching.
			if ( this.video?.pickSpeed?.() ) {
				return;
			}

			this.speedIndex = ( this.speedIndex + 1 ) % SPEEDS.length;
			this.setSpeed( SPEEDS[ this.speedIndex ] );
		} );

		for ( const [ name, sign ] of [
			[ 'back', -1 ],
			[ 'forward', 1 ],
		] as const ) {
			this.listen(
				this.root.querySelector( `.imgp__skip--${ name }` ),
				'click',
				() =>
					this.seekTo(
						this.media.currentTime + sign * this.config.skipSeconds
					)
			);
		}

		const more =
			this.root.querySelector< HTMLButtonElement >( '.imgp__more' );

		this.listen( more, 'click', () => {
			import( /* webpackChunkName: "imagina-extras" */ './extras' )
				.then( ( { openExtras } ) => more && openExtras( this, more ) )
				// Not fetched this time: the next press asks again.
				.catch( () => undefined );
		} );

		// The listener's speed, on a player that lets them change it back.
		try {
			const rate = Number( window.localStorage.getItem( SPEED_KEY ) );

			if ( this.speedButton && rate >= 0.5 && rate <= 3 && 1 !== rate ) {
				this.setSpeed( rate, false );
			}
		} catch {
			// Storage off.
		}

		this.bindSeek();
		this.syncVolumeUi();
	}

	private bindSeek(): void {
		const seek = this.seek;

		if ( ! seek ) {
			return;
		}

		const positionFromEvent = ( event: PointerEvent ): number => {
			const rect = seek.getBoundingClientRect();

			return rect.width > 0
				? clamp( ( event.clientX - rect.left ) / rect.width, 0, 1 )
				: 0;
		};

		this.listen( seek, 'pointerdown', ( event: PointerEvent ) => {
			// Let the browser handle secondary buttons and modified clicks.
			if ( event.button !== 0 ) {
				return;
			}

			this.scrubbing = true;
			seek.setPointerCapture( event.pointerId );
			this.root.classList.add( 'is-scrubbing' );
			this.previewProgress( positionFromEvent( event ) );
		} );

		this.listen( seek, 'pointermove', ( event: PointerEvent ) => {
			if ( ! this.scrubbing ) {
				return;
			}

			this.previewProgress( positionFromEvent( event ) );
		} );

		const release = ( event: PointerEvent ): void => {
			if ( ! this.scrubbing ) {
				return;
			}

			this.scrubbing = false;
			this.root.classList.remove( 'is-scrubbing' );

			const ratio = positionFromEvent( event );

			if ( this.duration() > 0 ) {
				this.seekTo( ratio * this.duration() );
			} else if ( this.element && ! this.live ) {
				// How long it is has not been asked yet: asked now, and gone
				// to as soon as it is known.
				this.pressedAt = ratio;
				this.element.preload = 'metadata';
			}
		};

		this.listen( seek, 'pointerup', release );

		/*
		 * The browser took the gesture back: the finger is moving the page.
		 * Nobody chose a moment, so the bar goes back to where it was.
		 */
		this.listen( seek, 'pointercancel', () => {
			this.scrubbing = false;
			this.root.classList.remove( 'is-scrubbing' );
			this.render();
		} );

		this.listen( seek, 'keydown', ( event: KeyboardEvent ) => {
			const duration = this.duration();
			const step = event.shiftKey ? 30 : 5;
			let handled = true;

			switch ( event.key ) {
				case 'ArrowRight':
				case 'ArrowUp':
					this.seekTo( this.media.currentTime + step );
					break;
				case 'ArrowLeft':
				case 'ArrowDown':
					this.seekTo( this.media.currentTime - step );
					break;
				case 'Home':
					this.seekTo( 0 );
					break;
				case 'End':
					this.seekTo( duration );
					break;
				case ' ':
				case 'Enter':
					this.toggle();
					break;
				default:
					handled = false;
			}

			if ( handled ) {
				event.preventDefault();
			}
		} );
	}

	private setupWaveform(): void {
		const canvas =
			this.root.querySelector< HTMLCanvasElement >( '.imgp__wave' );

		if ( ! canvas ) {
			return;
		}

		this.waveform = new Waveform( canvas, {
			barWidth: Math.max( 1, this.config.bars || 3 ),
			gap: Math.max( 0, this.config.gap ?? 1 ),
			reflection: this.config.centered
				? 0
				: clamp( this.config.reflection ?? 0.25, 0, 0.8 ),
			rounded: this.root.classList.contains( 'imgp--rounded' ),
			centered: Boolean( this.config.centered ),
		} );

		this.applyWaveColors();
		this.waveform.resize();

		const inline = this.root.dataset.peaks;

		if ( inline ) {
			this.waveform.setPeaks( decodePeaks( inline ) );
		} else {
			void this.loadPeaks();
		}

		if ( typeof ResizeObserver !== 'undefined' ) {
			this.resizeObserver = new ResizeObserver( () => {
				this.waveform?.resize();
				this.render();
			} );

			this.resizeObserver.observe( canvas );
		} else {
			this.listen( window, 'resize', () => {
				this.waveform?.resize();
				this.render();
			} );
		}
	}

	private applyWaveColors(): void {
		const styles = window.getComputedStyle( this.root );

		this.waveform?.setColors(
			styles.getPropertyValue( '--imgp-wave' ).trim(),
			styles.getPropertyValue( '--imgp-wave-progress' ).trim()
		);
	}

	/**
	 * Fill in a waveform the server did not have.
	 *
	 * Everything about the track is read before the first wait. A list moves
	 * on to the next one while this is out, and what was read afterwards was
	 * the next one's file, measured and stored for good under the name of the
	 * one before.
	 * @param ask Whether the site has yet to be asked for it.
	 */
	private async loadPeaks( ask = true ): Promise< void > {
		const { peaksKey: key, peaksToken, canCompute } = this.config;
		const { classList } = this.root;
		const current = (): boolean =>
			! this.destroyed && key === this.config.peaksKey;

		if ( ! key ) {
			classList.add( 'imgp--no-peaks' );

			return;
		}

		classList.add( 'is-analyzing' );

		// The analysing state drives a moving highlight. Whatever happens below,
		// that highlight stops: an animation with no end looks like a broken page.
		const stopAnalyzing = window.setTimeout(
			() => classList.remove( 'is-analyzing' ),
			ANALYZE_UI_TIMEOUT
		);

		const peaks = await import(
			/* webpackChunkName: "imagina-peaks" */ './waveless'
		)
			.then( ( { find } ) =>
				find( {
					runtime: this.runtime,
					key,
					token: canCompute ? peaksToken : '',
					src: this.signedSrc || this.media.src,
					resolution: this.config.resolution,
					ask,
					current,
					/*
					 * Only a file with an end can be measured, and until its
					 * length has arrived this may be a radio station: asking
					 * one for its size opens a connection, and counts a
					 * listener who is not there.
					 */
					measurable: () => {
						this.peaksWaiting = ! this.live && ! this.duration();

						return this.duration() > 0;
					},
				} )
			)
			.catch( () => null );

		window.clearTimeout( stopAnalyzing );

		// Another track has taken its place meanwhile. This shape is the
		// other one's, and so is the highlight.
		if ( ! current() ) {
			return;
		}

		classList.remove( 'is-analyzing' );
		// No waveform available: a plain progress bar rather than a row of
		// stubs that reads as a player that failed to load.
		classList.toggle( 'imgp--no-peaks', ! peaks?.length );

		if ( peaks?.length ) {
			this.waveform?.setPeaks( peaks );
		} else {
			this.waveform?.setPlaceholder();
		}
	}

	/**
	 * The floating player, from its own chunk — only a player set to follow
	 * the reader ever fetches it.
	 */
	private async setupSticky(): Promise< void > {
		if ( typeof IntersectionObserver === 'undefined' ) {
			return;
		}

		try {
			const { Sticky } = await import(
				/* webpackChunkName: "imagina-sticky" */ './sticky'
			);

			if ( this.destroyed ) {
				return;
			}

			this.sticky = new Sticky( {
				root: this.root,
				media: this.media,
				element: this.element,
				changed: () => {
					this.waveform?.resize();
					this.render();
				},
			} );
		} catch {
			// The player stays where it is, which is where it was anyway.
		}
	}

	/**
	 * The transcript and the chapters under the player, when it has any.
	 * @param element
	 */
	private async setupReading( element: HTMLMediaElement ): Promise< void > {
		const { read } = await twice(
			() =>
				import( /* webpackChunkName: "imagina-reading" */ './reading' )
		).catch( () => ( { read: null } ) );

		if ( read && ! this.destroyed ) {
			this.onDestroy(
				read( {
					root: this.root,
					element,
					media: this.media,
					i18n: this.runtime.i18n,
					chapters: this.config.chapters,
					seekTo: ( seconds ) => this.seekTo( seconds ),
				} )
			);
		}
	}

	private onDurationKnown(): void {
		const duration = this.duration();
		const element = this.element;

		/*
		 * A radio station. A browser told to fetch a file's details keeps the
		 * broadcast open for as long as it cares to, and the station counted
		 * a listener for everybody who only opened the page. Let go of, until
		 * somebody presses play. A stream hls.js plays is a blob, and its own
		 * affair.
		 */
		if (
			element &&
			Infinity === element.duration &&
			! element.src.startsWith( 'blob:' )
		) {
			this.live = true;
			this.root.classList.add( 'is-live' );
			this.setupRadio();

			if ( ! this.wanted && element.paused && ! element.autoplay ) {
				element.preload = 'none';
				element.src = this.signedSrc || element.src;
			}
		}

		if ( null !== this.pressedAt && duration > 0 ) {
			const at = this.pressedAt * duration;

			this.pressedAt = null;
			this.seekTo( at );
		}

		if ( this.peaksWaiting && duration > 0 ) {
			this.peaksWaiting = false;
			void this.loadPeaks( false );
		}

		if ( this.totalTimeEl && duration > 0 ) {
			this.totalTimeEl.textContent = formatTime( duration );
		}

		/*
		 * A remembered position at the very end, or past it — the file was
		 * replaced by a shorter one — is not somewhere to resume: playing
		 * from it ends at once and starts again from nothing, under a chip
		 * claiming otherwise. Forgotten, and the start time applies.
		 */
		if (
			this.resumedAt > 0 &&
			duration > 0 &&
			this.resumedAt >= duration - RESUME_WORTH
		) {
			this.resumedAt = 0;
			this.clearPosition();
			this.hideResume();
			this.seekTo(
				this.config.startTime > 0 ? this.config.startTime : 0
			);
		}

		this.render();
	}

	private onTimeUpdate = rafThrottle( (): void => {
		if ( this.scrubbing ) {
			return;
		}

		this.render();
	} );

	private onPlay(): void {
		for ( const other of instances ) {
			if ( other !== this && ! other.media.paused ) {
				other.media.pause();
			}
		}

		this.wanted = true;
		this.root.classList.add( 'is-playing' );
		this.pressed( true );

		// Colours can change after a theme swap or a dark-mode toggle.
		this.applyWaveColors();
		this.waveform?.resize();

		// Telling the phone and the page what plays, and counting it: loaded
		// by the first play, and not by a page nobody presses play on.
		if ( undefined === this.playing ) {
			this.playing = null;

			import( /* webpackChunkName: "imagina-playing" */ './playing' )
				.then( ( { Playing } ) => {
					this.playing = this.destroyed ? null : new Playing( this );
				} )
				.catch( () => undefined );
		}
	}

	/** A broadcast is dialled again when it drops; a file is not. */
	private setupRadio(): void {
		import( /* webpackChunkName: "imagina-radio" */ './radio' )
			.then( ( { Radio } ) => {
				if ( ! this.destroyed && this.live ) {
					this.radio ??= new Radio( this );
				}
			} )
			// Without it, it plays until the connection drops.
			.catch( () => undefined );
	}

	private onPause(): void {
		this.wanted = false;
		this.root.classList.remove( 'is-playing', 'is-buffering' );
		this.pressed( false );
	}

	/**
	 * Say whether it is playing, on the play button. Words beside its icon
	 * name the button themselves — "Play" laid over them would hide them from
	 * a screen reader — so a button with words only says it is pressed.
	 *
	 * @param on Whether it is playing now.
	 */
	pressed( on: boolean ): void {
		const button = this.playButton;

		button?.setAttribute( 'aria-pressed', String( on ) );

		if ( button?.hasAttribute( 'aria-label' ) ) {
			button.setAttribute(
				'aria-label',
				( on ? this.runtime.i18n.pause : this.runtime.i18n.play ) ??
					( on ? 'Pause' : 'Play' )
			);
		}
	}

	/**
	 * What happens at the end of a track: `reset`, `loop` or `stop`.
	 *
	 * Read by a playlist, which decides the end of a list for itself.
	 */
	get endBehaviour(): string {
		return this.config.onEnd;
	}

	/**
	 * Set by a playlist that owns what happens at the end of each track. A
	 * player looping its track while the list moved on to the next one
	 * started a play the next track's load interrupted at once.
	 */
	endHandledElsewhere = false;

	private onEnded(): void {
		// A broadcast does not end: the station has hung up.
		if ( this.live && ! this.endHandledElsewhere ) {
			this.wanted = true;
			this.fail();

			return;
		}

		this.root.classList.remove( 'is-playing' );
		this.clearPosition();

		if ( this.endHandledElsewhere ) {
			this.render();

			return;
		}

		if ( 'loop' === this.config.onEnd && ! this.holdAtEnd ) {
			this.seekTo( 0 );
			this.start();

			return;
		}

		// `stop` leaves the playhead where it finished; `reset` rewinds it.
		if ( 'stop' !== this.config.onEnd ) {
			this.seekTo( 0 );
		}

		this.render();
	}

	private previewProgress( ratio: number ): void {
		const duration = this.duration();

		this.waveform?.setProgress( ratio );

		if ( this.progressEl ) {
			this.progressEl.style.transform = `scaleX(${ ratio })`;
		}

		if ( duration > 0 ) {
			this.paintTime( ratio * duration, ratio );
		}
	}

	private render(): void {
		const duration = this.duration();
		const ratio =
			duration > 0
				? clamp( this.media.currentTime / duration, 0, 1 )
				: this.pressedAt ?? 0;

		this.waveform?.setProgress( ratio );

		if ( this.progressEl ) {
			this.progressEl.style.transform = `scaleX(${ ratio })`;
		}

		this.paintTime( this.media.currentTime, ratio );
	}

	private paintTime( time: number, ratio: number ): void {
		if ( this.currentTimeEl ) {
			this.currentTimeEl.textContent = formatTime( time );

			// The elapsed badge rides the playhead, the way the waveform players
			// people are used to behave. A video's clock is text on the bar
			// and stays where it is.
			if ( ! this.config.video ) {
				this.currentTimeEl.style.left = `${ ratio * 100 }%`;
			}
		}

		if ( this.seek ) {
			this.seek.setAttribute(
				'aria-valuenow',
				String( Math.round( ratio * 100 ) )
			);
			this.seek.setAttribute( 'aria-valuetext', formatTime( time ) );
		}
	}

	private syncVolumeUi(): void {
		const muted = this.media.muted || this.media.volume === 0;

		this.root.classList.toggle( 'is-muted', muted );
		this.muteButton?.setAttribute(
			'aria-pressed',
			muted ? 'true' : 'false'
		);
		this.muteButton?.setAttribute(
			'aria-label',
			muted
				? this.runtime.i18n.unmute ?? 'Unmute'
				: this.runtime.i18n.mute ?? 'Mute'
		);

		if ( this.volumeSlider ) {
			const level = muted ? 0 : this.media.volume;

			this.volumeSlider.value = String( level );
			this.volumeSlider.style.setProperty(
				'--imgp-volume',
				level * 100 + '%'
			);
		}
	}

	duration(): number {
		if (
			Number.isFinite( this.media.duration ) &&
			this.media.duration > 0
		) {
			return this.media.duration;
		}

		return this.config.duration > 0 ? this.config.duration : 0;
	}

	/**
	 * Stop at the end of this file rather than going on to the next or
	 * round again: the sleep timer's "end of this one".
	 */
	holdAtEnd = false;

	/**
	 * What the current file is called in this browser's storage: its
	 * position, and the bookmarks a listener puts in it.
	 *
	 * The waveform key only exists for a player that draws one, and a video
	 * on YouTube has no `src` of its own — so two such videos on one site
	 * shared a single empty key, and each opened where the other had
	 * stopped. The layer key is minted from the source for every player.
	 */
	get trackKey(): string {
		return this.config.peaksKey || this.config.layerKey || this.media.src;
	}

	/** Where this player's position is kept. */
	private storageKey(): string {
		return `${ STORAGE_PREFIX }${ this.trackKey }`;
	}

	/**
	 * Go back to where this viewer stopped, if they stopped somewhere.
	 *
	 * @return Whether a position was restored.
	 */
	private restorePosition(): boolean {
		this.hideResume();
		this.resumedAt = 0;
		this.lastSaved = -1;

		if ( ! this.config.remember ) {
			return false;
		}

		try {
			const stored = Number(
				window.localStorage.getItem( this.storageKey() ) ?? 0
			);

			if ( ! ( stored >= RESUME_WORTH ) ) {
				return false;
			}

			const duration = this.duration();

			// Known to be at the end already: not a place to resume.
			if ( duration > 0 && stored >= duration - RESUME_WORTH ) {
				this.clearPosition();

				return false;
			}

			this.resumedAt = stored;
			this.lastSaved = Math.floor( stored );
			this.seekTo( stored );
			this.offerResume( stored );

			return true;
		} catch {
			// Storage can be unavailable in private mode; the player still works.
			return false;
		}
	}

	/**
	 * Keep the position as playback moves, and when the visitor leaves.
	 *
	 * It used to be written from the animation-frame loop, which a browser
	 * stops in a background tab — so a listener who switched tabs for half
	 * an hour came back to where they switched — and four times a second
	 * while visible, whether or not the second had changed. Now on each new
	 * second, on pause, and when the page is hidden or closed.
	 */
	private bindPositionSaving(): void {
		if ( ! this.config.remember ) {
			return;
		}

		const save = (): void => this.savePosition();
		const leaving = (): void => {
			if ( 'hidden' === document.visibilityState ) {
				this.savePosition( true );
			}
		};
		const closing = (): void => this.savePosition( true );

		this.listen( this.media, 'timeupdate', save );
		this.listen( this.media, 'pause', closing );
		this.listen( document, 'visibilitychange', leaving );
		this.listen( window, 'pagehide', closing );
	}

	private savePosition( force = false ): void {
		if ( ! this.config.remember || this.scrubbing ) {
			return;
		}

		const second = Math.floor( this.media.currentTime );

		if (
			second < RESUME_WORTH ||
			( ! force && second === this.lastSaved )
		) {
			return;
		}

		// The end is not a position worth keeping; `ended` clears it.
		const duration = this.duration();

		if ( duration > 0 && second >= duration - 1 ) {
			return;
		}

		this.lastSaved = second;

		try {
			window.localStorage.setItem( this.storageKey(), String( second ) );
		} catch {
			// Ignored.
		}
	}

	/**
	 * Take the "resume from" offer down — for a link to a moment, which says
	 * where to be more precisely than a memory does.
	 */
	dismissResume(): void {
		this.resumedAt = 0;
		this.hideResume();
	}

	/**
	 * Say where playback is picking up from, and offer the beginning.
	 *
	 * The chip is in its own chunk; a page where nothing is resumed never
	 * fetches it.
	 * @param seconds
	 */
	private offerResume( seconds: number ): void {
		import( /* webpackChunkName: "imagina-resume" */ './resume' )
			.then( ( { offerResume } ) => {
				// Gone before it arrived: the viewer, or a link, already
				// moved the playhead somewhere else.
				if (
					this.destroyed ||
					this.resumedAt !== seconds ||
					Math.abs( this.media.currentTime - seconds ) > 1
				) {
					return;
				}

				this.hideResume();
				this.resumeHide = offerResume(
					{
						root: this.root,
						media: this.media,
						i18n: this.runtime.i18n,
						restart: () => {
							this.clearPosition();
							this.seekTo( 0 );
						},
					},
					seconds
				);
			} )
			.catch( () => undefined );
	}

	private hideResume(): void {
		this.resumeHide?.();
		this.resumeHide = null;
	}

	/**
	 * Back to the beginning of this file, and forget where it was: a course
	 * started over starts its first lesson at nought.
	 */
	startOver(): void {
		this.dismissResume();
		this.clearPosition();
		this.seekTo( 0 );
	}

	private clearPosition(): void {
		this.lastSaved = -1;

		try {
			window.localStorage.removeItem( this.storageKey() );
		} catch {
			// Ignored.
		}
	}

	/**
	 * @param rate
	 * @param remember Keep it for every player on the site: a listener who
	 *                 likes a podcast at 1.5× likes the next one at 1.5×.
	 */
	setSpeed( rate: number, remember = true ): void {
		const index = SPEEDS.indexOf( rate );

		if ( index >= 0 ) {
			this.speedIndex = index;
		}

		this.media.playbackRate = rate;
		// Survives the next file, which resets the rate to this.
		this.media.defaultPlaybackRate = rate;

		if ( remember ) {
			try {
				window.localStorage.setItem( SPEED_KEY, String( rate ) );
			} catch {
				// Storage off: this page keeps it, the next does not.
			}
		}

		const button = this.speedButton;

		if ( button ) {
			// Its name ends in the speed, as the server wrote it.
			button.textContent = `${ rate }×`;
			button.setAttribute(
				'aria-label',
				( button.getAttribute( 'aria-label' ) ?? '' ).replace(
					/\S+$/,
					button.textContent
				)
			);
		}
	}

	seekTo( seconds: number ): void {
		const duration = this.duration();
		const target =
			duration > 0
				? clamp( seconds, 0, duration )
				: Math.max( 0, seconds );

		try {
			this.media.currentTime = target;
		} catch {
			// Seeking before metadata is known throws in some browsers.
		}

		this.render();
	}

	toggle(): void {
		const element = this.element;

		if ( this.radio?.hold() ) {
			this.wanted = false;
		} else if ( this.trouble ) {
			this.retry();
		} else if ( this.media.paused ) {
			/*
			 * A live stream — a radio station — picks up where the broadcast
			 * is now, not where it was paused: the browser holds the minutes
			 * it had buffered, and after a long pause a connection the
			 * station has already closed. Asked for again, it starts at the
			 * live edge. A stream hls.js plays is a blob and manages that
			 * itself.
			 */
			if ( element && this.live && element.currentTime > 0 ) {
				element.src = this.signedSrc || element.src;
			}

			this.start();
		} else {
			this.wanted = false;
			this.media.pause();
		}
	}

	/** Play, and see to it when it does not. */
	private start(): void {
		this.wanted = true;
		this.media.play().catch( ( error: unknown ) => {
			if ( ! isBenignRefusal( error ) ) {
				void this.recoverSource();
			}
		} );
	}

	/**
	 * It did not play, and there is nothing left to try without being asked.
	 *
	 * Said only to somebody who pressed play: a file that turns out to be
	 * missing while the page loads is not yet anybody's problem. It used to be
	 * said to nobody — the button went down, nothing sounded, and the only
	 * way to try again was to load the page again.
	 */
	fail(): false {
		// Told twice, by the element and by the play it refused: once it has
		// been given up on, the second does not start all over.
		if ( this.wanted && ! this.trouble && this.radio?.lost() ) {
			return false;
		}

		this.heldAt = this.media.currentTime || this.heldAt;
		this.root.classList.add( 'has-error' );
		this.root.classList.remove( 'is-buffering', 'is-playing' );
		this.pressed( false );

		if ( ! this.wanted || this.trouble || this.destroyed ) {
			return false;
		}

		const { i18n } = this.runtime;
		const box = document.createElement( 'div' );
		const text = document.createElement( 'span' );
		const again = document.createElement( 'button' );
		const elsewhere = this.config.video?.watchUrl;

		box.className = 'imgp__trouble';
		box.setAttribute( 'role', 'alert' );
		text.textContent =
			( false === navigator.onLine ? i18n.offline : i18n.failed ) ??
			'This could not be played.';
		again.type = 'button';
		again.textContent = i18n.retry ?? 'Try again';
		again.addEventListener( 'click', () => {
			this.retry();
			// The button goes with the note, and the keyboard with it.
			this.playButton?.focus();
		} );
		box.append( text, again );

		// Somebody else's to serve, and theirs may be the way to it.
		if ( elsewhere ) {
			const link = document.createElement( 'a' );

			link.href = elsewhere;
			link.target = '_blank';
			link.rel = 'noopener noreferrer';
			link.textContent = i18n.watchThere ?? 'Watch it there';
			box.append( link );
		}

		( this.root.querySelector( '.imgp__stage' ) ?? this.root ).append(
			box
		);
		this.trouble = box;

		return false;
	}

	private clearTrouble(): void {
		this.trouble?.remove();
		this.trouble = null;
		this.root.classList.remove( 'has-error' );
	}

	/** The same file again, from where it stopped. */
	private retry(): void {
		const src = this.signedSrc || this.media.src;

		this.clearTrouble();
		this.sourceRefreshed = false;

		// A provider's frame is built again; a stream is taken up again by
		// what plays it.
		if ( ! this.element || this.video?.replaceSource?.( src ) ) {
			this.start();

			return;
		}

		this.reload( src, this.media.currentTime || this.heldAt, true );
	}

	/**
	 * A protected file is served through a signed link that expires. A page held
	 * in a full-page cache outlives its own URLs, so rather than shortening the
	 * cache, ask for a fresh link once and pick up where playback stopped.
	 */
	private recoverSource(): Promise< boolean > {
		/*
		 * The element's own error and the refusal of the play that ran into
		 * it are one failure told twice. The second used to find the refresh
		 * already spent and give up while the first was still asking.
		 */
		this.recovering ??= this.refreshLink().finally( () => {
			this.recovering = null;
		} );

		return this.recovering;
	}

	private async refreshLink(): Promise< boolean > {
		const { protectedId } = this.config;

		if ( ! protectedId || this.sourceRefreshed || ! this.runtime.restUrl ) {
			return this.fail();
		}

		this.sourceRefreshed = true;
		this.heldAt = this.media.currentTime || this.heldAt;

		try {
			const { freshLink } = await import(
				/* webpackChunkName: "imagina-renew" */ './renew'
			);
			const url = await freshLink(
				this.runtime,
				protectedId,
				this.signedSrc
			);

			// The list moved on while this was being asked.
			if ( this.destroyed || protectedId !== this.config.protectedId ) {
				return false;
			}

			this.clearTrouble();

			/*
			 * A link lasts minutes and a lecture lasts hours, so a long session
			 * expires more than once. The one-refresh guard stops a loop on a
			 * link that is refused outright; once the new one has played for a
			 * while, the next expiry deserves a refresh of its own.
			 */
			window.setTimeout( () => {
				this.sourceRefreshed = false;
			}, SOURCE_REFRESH_GRACE );

			// A stream is fed by hls.js through a MediaSource; handing the
			// element the manifest's address would play nothing in any browser
			// but Safari. The stream takes the new address itself.
			if ( this.video?.replaceSource?.( url ) ) {
				this.signedSrc = url;

				return true;
			}

			// Playing if it was asked to, not if it was: a press on a link
			// that had run out never got as far as playing, and had to be
			// pressed twice.
			this.reload( url, this.heldAt, this.wanted );

			return true;
		} catch {
			return this.destroyed || protectedId !== this.config.protectedId
				? false
				: this.fail();
		}
	}

	/**
	 * Another file for the same video — another quality — carried on from
	 * the same moment, and refreshed from its own library file when its
	 * signed address runs out.
	 * @param src
	 * @param protectedId
	 */
	switchSource( src: string, protectedId: number ): void {
		this.config.protectedId = protectedId;
		this.sourceRefreshed = false;
		this.reload( src, this.media.currentTime, ! this.media.paused );
	}

	/**
	 * A new address in the element, at the same moment and playing if it was.
	 * @param url
	 * @param at
	 * @param playing
	 */
	reload( url: string, at: number, playing: boolean ): void {
		this.signedSrc = url;
		this.media.src = url;
		// Only a real element reloads. A provider link is not ours to sign
		// and never expires, so there is nothing here for a stand-in to do.
		this.element?.load();

		// A broadcast has no moment to go back to.
		if ( at > 0 && ! this.live ) {
			this.media.addEventListener(
				'loadedmetadata',
				() => this.seekTo( at ),
				{ once: true }
			);
		}

		if ( playing ) {
			this.start();
		}
	}

	/**
	 * Calls to action, bars and email gates — for audio as much as video.
	 *
	 * Its own chunk, because most players carry none and a feature nobody
	 * configured should not be downloaded by anybody.
	 */
	private async setupLayers(): Promise< void > {
		try {
			const { LayerStack } = await twice(
				() =>
					import(
						/* webpackChunkName: "imagina-layers" */ './layers'
					)
			);

			if ( this.destroyed ) {
				return;
			}

			this.layers = new LayerStack( {
				root: this.root,
				media: this.media,
				config: this.config,
				runtime: this.runtime,
			} );
		} catch {
			// The layers stay hidden, which is the same as not having them. The
			// track plays either way.
		}
	}

	/**
	 * Swap in a different track without tearing the player down.
	 *
	 * A playlist that rebuilt the player for every item would lose the volume
	 * the listener set, the speed they chose and the element they had focused,
	 * and would flash the whole shell on every click. This changes what is
	 * playing and leaves everything about the player alone; the list, which
	 * knows what each track is called, writes that.
	 *
	 * @param track The item to play.
	 * @param play  Whether to start it. False when restoring a page's last item.
	 */
	loadTrack( track: TrackChange, play = true ): void {
		this.savePosition();
		this.hideResume();
		this.playing?.switchTrack();
		this.radio?.destroy();
		this.radio = null;
		this.config.stats = track.stats;
		this.config.title = track.title;
		this.config.artist = track.artist;
		this.config.art = track.thumbnail || track.poster;
		this.config.station = track.station;

		// Its own name and its own grant: a waveform measured for this track
		// is stored as this track's.
		this.config.peaksKey = track.peaksKey ?? '';
		this.config.peaksToken = track.peaksToken ?? '';
		this.config.canCompute = Boolean( track.peaksToken );
		this.config.duration = track.duration ?? 0;
		this.config.protectedId = track.protectedId ?? 0;
		this.sourceRefreshed = false;
		this.peaksWaiting = false;
		this.pressedAt = null;
		this.heldAt = 0;
		this.live = false;
		this.wanted = play;
		this.clearTrouble();
		this.root.classList.remove( 'is-live', 'is-analyzing' );

		if ( this.config.video ) {
			this.config.video.watchUrl = track.provider ? track.src : '';
			this.root.classList.remove( 'is-started' );
		}

		// What the viewer closes or reaches on this track is remembered
		// against this track, not the one the page opened with.
		if ( track.layerKey ) {
			this.config.layerKey = track.layerKey;
		}

		if ( track.provider && this.standIn?.load ) {
			this.standIn.load(
				track.providerId ?? '',
				track.providerHash ?? '',
				play
			);
			this.render();
			this.restorePosition();

			return;
		}

		// The waveform belongs to the file, so it goes with it. Cleared before
		// the new source loads rather than after, or the old shape is on screen
		// under the new track for as long as the fetch takes.
		this.waveform?.clear();
		this.root.classList.remove( 'imgp--no-peaks' );

		this.media.src = track.src;
		this.signedSrc = track.src;
		this.element?.load();

		if ( track.peaks ) {
			this.waveform?.setPeaks( decodePeaks( track.peaks ) );
		} else if ( this.config.peaksKey ) {
			void this.loadPeaks();
		}

		if ( track.station ) {
			this.live = true;
			this.root.classList.add( 'is-live' );
			this.setupRadio();
		}

		this.render();
		this.restorePosition();

		if ( play ) {
			this.start();
		}
	}

	destroy(): void {
		this.destroyed = true;

		for ( const undo of this.undo ) {
			undo();
		}

		this.undo.length = 0;
		this.clearTrouble();
		// A player that stops by leaving the page is not told that it did.
		this.root.classList.remove(
			'is-playing',
			'is-buffering',
			'is-analyzing'
		);
		this.pressed( false );
		this.hideResume();
		this.sticky?.destroy();
		this.layers?.destroy();
		this.playing?.destroy();
		this.radio?.destroy();
		this.resizeObserver?.disconnect();
		this.video?.destroy();
		// A provider stand-in holds an iframe and a polling timer; neither
		// went away with the player before this.
		this.standIn?.destroy();

		instances.delete( this );
	}
}
