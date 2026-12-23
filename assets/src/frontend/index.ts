import './public-path';
import { Player } from './player';
import type { Playlist } from './playlist';
import type { RuntimeData, TrackChange, VideoConfig } from './types';
import { twice } from './utils';
import './style.scss';

const SELECTOR = '[data-imagina-player]';

const PLAYLIST_SELECTOR = '[data-imagina-playlist]';

const initialised = new WeakSet< HTMLElement >();

/** Players by root element, so a playlist can find the one it belongs to. */
const players = new WeakMap< HTMLElement, Player >();

/** Playlists by root element, so one that leaves the page can be let go. */
const playlists = new WeakMap< HTMLElement, Playlist >();

function runtime(): RuntimeData {
	return (
		window.imaginaPlayer ?? {
			restUrl: '',
			lazyInit: true,
			maxComputeBytes: 25 * 1024 * 1024,
			i18n: {},
		}
	);
}

function create( root: HTMLElement ): void {
	if ( initialised.has( root ) ) {
		return;
	}

	initialised.add( root );

	/*
	 * A video on YouTube or Vimeo has no element to drive, so a stand-in has to
	 * exist before the player is built. That lives in its own chunk and arrives
	 * asynchronously; everything else stays synchronous, so a page of audio
	 * players pays nothing for this.
	 */
	let config: { video?: VideoConfig } = {};

	try {
		config = JSON.parse( root.dataset.imaginaPlayer || '{}' );
	} catch {
		// One player with a mangled attribute — a filter, a minifier — is one
		// player that does not start, not a batch of them. The browser's own
		// controls are there for it.
		root.classList.add( 'imgp--native' );

		return;
	}

	if ( config.video?.provider ) {
		void start( root, config.video );

		return;
	}

	build( root, null );
}

async function start( root: HTMLElement, video: VideoConfig ): Promise< void > {
	try {
		const { createProviderMedia } = await twice(
			() =>
				import(
					/* webpackChunkName: "imagina-provider" */ './provider'
				)
		);

		const standIn = createProviderMedia( root, video );

		build( root, standIn );

		// After the player exists, so the chrome is already listening when the
		// first `play` arrives.
		void standIn?.start();
	} catch ( error ) {
		// Without the part that plays it, the video's own page. The link was
		// in the markup all along, inside a `<noscript>` nobody with a script
		// ever sees, under a play button that did nothing.
		const link = document.createElement( 'a' );

		link.className = 'imgp__embed-link';
		link.href = video.watchUrl ?? '';
		link.textContent = runtime().i18n.watchThere ?? 'Watch it there';
		root.classList.add( 'imgp--bare' );
		root.querySelector( '.imgp__embed' )?.replaceChildren( link );

		if ( window.console ) {
			window.console.warn( 'Imagina Player:', error );
		}
	}
}

/** Callers waiting for a player that is still being built. */
const waiting = new WeakMap<
	HTMLElement,
	Array< ( player: Player ) => void >
>();

function build(
	root: HTMLElement,
	standIn: ConstructorParameters< typeof Player >[ 2 ]
): void {
	try {
		const player = new Player( root, runtime(), standIn );

		players.set( root, player );

		for ( const callback of waiting.get( root ) ?? [] ) {
			callback( player );
		}

		waiting.delete( root );
	} catch ( error ) {
		// A single broken player must not take the rest of the page with it,
		// and has the browser's own controls to fall back on.
		root.classList.add( 'imgp--native' );

		if ( window.console ) {
			window.console.warn( 'Imagina Player:', error );
		}
	}
}

let observer: IntersectionObserver | null = null;

function observe( root: HTMLElement ): void {
	if ( ! runtime().lazyInit || ! ( 'IntersectionObserver' in window ) ) {
		create( root );

		return;
	}

	if ( ! observer ) {
		observer = new IntersectionObserver(
			( entries ) => {
				for ( const entry of entries ) {
					if ( entry.isIntersecting ) {
						observer?.unobserve( entry.target );
						create( entry.target as HTMLElement );
					}
				}
			},
			// Start a little before the player is on screen so its waveform is
			// already drawn by the time the reader gets to it.
			{ rootMargin: '200px 0px' }
		);
	}

	observer.observe( root );
}

export function scan( scope: ParentNode = document ): void {
	scope.querySelectorAll< HTMLElement >( SELECTOR ).forEach( observe );
	scope.querySelectorAll< HTMLElement >( PLAYLIST_SELECTOR ).forEach( wire );
}

/**
 * Give a playlist control of the player inside it.
 *
 * The list is already usable before this runs — every item is a link to its own
 * file — so this is an upgrade, not the feature. Which is why a failure to load
 * the chunk is survivable and silent.
 * @param root
 */
function wire( root: HTMLElement ): void {
	if ( initialised.has( root ) ) {
		return;
	}

	initialised.add( root );

	const host = root.querySelector< HTMLElement >( SELECTOR );

	if ( ! host ) {
		return;
	}

	const data = root.getAttribute( 'data-imagina-playlist' );

	if ( ! data ) {
		return;
	}

	let tracks: TrackChange[];

	try {
		tracks = JSON.parse( data ) as TrackChange[];
	} catch {
		return;
	}

	/*
	 * The player has to exist before the playlist can drive it, and it may
	 * not yet: a lazily initialised one waits to be scrolled to, and one for
	 * a YouTube or Vimeo video waits for its stand-in to arrive. Asking for
	 * it synchronously found nothing for those, and a list of YouTube videos
	 * never got its runtime at all.
	 */
	withPlayer( host, ( player ) => {
		twice(
			() =>
				import(
					/* webpackChunkName: "imagina-playlist" */ './playlist'
				)
		)
			.then( ( module ) => {
				if ( ! root.isConnected ) {
					return;
				}

				const playlist = new module.Playlist( root, player, tracks );

				playlists.set( root, playlist );

				void playlist.settled.then( () => {
					for ( const callback of waitingLists.get( root ) ?? [] ) {
						callback( playlist );
					}

					waitingLists.delete( root );
				} );
			} )
			.catch( () => undefined );
	} );
}

/** Callers waiting for a list that is still on its way. */
const waitingLists = new WeakMap<
	HTMLElement,
	Array< ( playlist: Playlist ) => void >
>();

/**
 * Run something against a list, once it is where it opens.
 *
 * Also builds the player in it, if that is still waiting to be scrolled to:
 * the list is made only once there is one.
 * @param root
 * @param callback
 */
function withPlaylist(
	root: HTMLElement,
	callback: ( playlist: Playlist ) => void
): void {
	const existing = playlists.get( root );

	if ( existing ) {
		void existing.settled.then( () => callback( existing ) );

		return;
	}

	waitingLists.set( root, [
		...( waitingLists.get( root ) ?? [] ),
		callback,
	] );

	const host = root.querySelector< HTMLElement >( SELECTOR );

	if ( host ) {
		withPlayer( host, () => undefined );
	}
}

/**
 * Run something against a player, building it first if it is still waiting
 * to be scrolled to.
 *
 * A timestamp button above the fold points at a player below it that a lazy
 * page has not built yet, and a provider video is built only once its
 * stand-in has arrived — so "the player for this root" is a promise, not a
 * lookup.
 * @param root
 * @param callback
 */
function withPlayer(
	root: HTMLElement,
	callback: ( player: Player ) => void
): void {
	const existing = players.get( root );

	if ( existing ) {
		callback( existing );

		return;
	}

	waiting.set( root, [ ...( waiting.get( root ) ?? [] ), callback ] );
	observer?.unobserve( root );
	create( root );
}

/**
 * Links to a moment and timestamp buttons live in their own chunk, fetched
 * the first time a page shows it needs them: an address carrying `t=`, or
 * a click on a button the shortcode wrote.
 */
function moments(): Promise< typeof import('./moments') > {
	return import( /* webpackChunkName: "imagina-moments" */ './moments' );
}

function bindMoments(): void {
	/*
	 * Fetched ahead when the page has timestamp buttons. The press then runs
	 * the seek and the play in the same task as the click: Safari before
	 * 16.4 forgets that a person pressed something once a fetch has come
	 * back in between, and refused to start the sound.
	 */
	if ( document.querySelector( '[data-imgp-time]' ) ) {
		moments().catch( () => undefined );
	}

	if ( /[?#&]t=/.test( window.location.search + window.location.hash ) ) {
		moments()
			.then( ( m ) => m.followDeepLink( withPlayer, withPlaylist ) )
			.catch( () => undefined );
	}

	// Delegated, so buttons written by the shortcode, by a theme or added by
	// an AJAX load all work, and a button placed before its player finds it.
	document.addEventListener( 'click', ( event ) => {
		const button = (
			event.target as HTMLElement | null
		 )?.closest< HTMLElement >( '[data-imgp-time]' );

		if ( ! button ) {
			return;
		}

		event.preventDefault();
		moments()
			.then( ( m ) => m.pressTimestamp( button, withPlayer ) )
			.catch( () => undefined );
	} );
}

/**
 * Tear down the players inside a node that has left the page.
 *
 * Unless it has not left: moving an element is a removal and an insertion,
 * and page builders move them all the time — tabs, accordions, sliders, a
 * header that becomes sticky. By the time this runs a moved player is back in
 * the document, and destroying it left a working-looking player that did
 * nothing. A player that really did leave is forgotten entirely, so that if
 * it is ever put back it is built again from scratch.
 * @param node
 */
function forget( node: HTMLElement ): void {
	const roots = [
		...( node.matches( SELECTOR ) ? [ node ] : [] ),
		...Array.from( node.querySelectorAll< HTMLElement >( SELECTOR ) ),
	];

	for ( const root of roots ) {
		if ( root.isConnected ) {
			continue;
		}

		players.get( root )?.destroy();
		players.delete( root );
		waiting.delete( root );
		initialised.delete( root );
		observer?.unobserve( root );
	}

	const lists = [
		...( node.matches( PLAYLIST_SELECTOR ) ? [ node ] : [] ),
		...Array.from(
			node.querySelectorAll< HTMLElement >( PLAYLIST_SELECTOR )
		),
	];

	for ( const list of lists ) {
		if ( list.isConnected ) {
			continue;
		}

		playlists.get( list )?.destroy();
		playlists.delete( list );
		initialised.delete( list );
	}
}

function boot(): void {
	// Said to the stylesheet, which brings the browser's own controls back
	// when nobody says it: see `.imgp__media`.
	document.documentElement.classList.add( 'imgp-js' );
	scan();
	bindMoments();

	// Players injected later — infinite scroll, AJAX filters, the block editor
	// preview — are picked up without a second script.
	if ( 'MutationObserver' in window ) {
		new MutationObserver( ( mutations ) => {
			for ( const mutation of mutations ) {
				for ( const node of Array.from( mutation.addedNodes ) ) {
					if ( ! ( node instanceof HTMLElement ) ) {
						continue;
					}

					if ( node.matches( SELECTOR ) ) {
						observe( node );
					}

					if ( node.matches( PLAYLIST_SELECTOR ) ) {
						wire( node );
					}

					scan( node );
				}

				/*
				 * And the ones that left. Only additions were watched, so a
				 * player removed by the same infinite scroll or AJAX filter
				 * that added it kept its canvases, its decoded peaks and its
				 * listeners for the life of the page, and stayed in the set
				 * every play walks.
				 */
				for ( const node of Array.from( mutation.removedNodes ) ) {
					if ( ! ( node instanceof HTMLElement ) ) {
						continue;
					}

					forget( node );
				}
			}
		} ).observe( document.body, { childList: true, subtree: true } );
	}
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', boot );
} else {
	boot();
}
