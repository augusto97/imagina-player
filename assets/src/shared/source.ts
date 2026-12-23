/**
 * What kind of thing an address points at, decided in the browser.
 *
 * The server has the authoritative version of this in `Media\Provider`; this is
 * the editor's copy, and it exists so an author finds out what they pasted
 * before they save rather than after they publish. The two must agree, so the
 * shapes they accept are kept deliberately identical and a test renders the
 * same list of addresses through both.
 *
 * Strict on purpose. A host is compared against exact names rather than
 * searched for, because `youtube.com.example.net` contains "youtube.com" and
 * is not YouTube.
 */

export type SourceKind = 'youtube' | 'vimeo' | 'file' | 'hls' | 'unknown';

export interface Source {
	kind: SourceKind;
	/** The provider's identifier, when there is one. */
	id: string;
	/** Vimeo's unlisted hash. */
	hash: string;
}

const HOSTS: Record< string, readonly string[] > = {
	youtube: [
		'youtube.com',
		'www.youtube.com',
		'm.youtube.com',
		'music.youtube.com',
		'youtu.be',
		'www.youtu.be',
		'youtube-nocookie.com',
		'www.youtube-nocookie.com',
	],
	vimeo: [ 'vimeo.com', 'www.vimeo.com', 'player.vimeo.com' ],
};

/** Extensions a browser will play from a `<video>` element. */
const VIDEO = [ 'mp4', 'm4v', 'webm', 'ogv', 'ogg', 'mov' ];

const AUDIO = [ 'mp3', 'm4a', 'aac', 'oga', 'wav', 'flac', 'opus', 'weba' ];

export function identify( raw: string ): Source {
	const nothing: Source = { kind: 'unknown', id: '', hash: '' };
	const value = raw.trim();

	if ( ! value ) {
		return nothing;
	}

	let url: URL;

	try {
		url = new URL( value );
	} catch {
		// A path rather than an address — a media library file, usually.
		return extension( value )
			? { ...nothing, kind: fileKind( value ) }
			: nothing;
	}

	if ( 'http:' !== url.protocol && 'https:' !== url.protocol ) {
		return nothing;
	}

	const host = url.hostname.toLowerCase();

	if ( HOSTS.youtube.includes( host ) ) {
		const id = youtubeId( host, url );

		return id ? { kind: 'youtube', id, hash: '' } : nothing;
	}

	if ( HOSTS.vimeo.includes( host ) ) {
		return vimeo( url );
	}

	const ext = extension( url.pathname );

	return ext ? { ...nothing, kind: fileKind( url.pathname ) } : nothing;
}

function extension( path: string ): string {
	const name = path.split( '/' ).pop() ?? '';
	const dot = name.lastIndexOf( '.' );

	return dot > 0 ? name.slice( dot + 1 ).toLowerCase() : '';
}

function fileKind( path: string ): SourceKind {
	const ext = extension( path );

	if ( 'm3u8' === ext ) {
		return 'hls';
	}

	return VIDEO.includes( ext ) || AUDIO.includes( ext ) ? 'file' : 'unknown';
}

function youtubeId( host: string, url: URL ): string {
	const segments = url.pathname.split( '/' ).filter( Boolean );
	const valid = ( id: string ): string =>
		/^[A-Za-z0-9_-]{11}$/.test( id ) ? id : '';

	if ( 'youtu.be' === host || 'www.youtu.be' === host ) {
		return valid( segments[ 0 ] ?? '' );
	}

	const v = url.searchParams.get( 'v' );

	if ( v ) {
		return valid( v );
	}

	if (
		segments[ 1 ] &&
		[ 'embed', 'shorts', 'live', 'v' ].includes( segments[ 0 ] )
	) {
		return valid( segments[ 1 ] );
	}

	return '';
}

/**
 * Every shape of Vimeo address that names one video — the same table the
 * server reads (`Provider::VIMEO_PATHS`), so the editor and the page agree on
 * what a pasted address is.
 */
const VIMEO_PATHS = [
	/^\/(\d{6,12})(?:\/([A-Za-z0-9]{6,20}))?\/?$/,
	/^\/video\/(\d{6,12})\/?$/,
	/^\/channels\/[^/]+\/(\d{6,12})\/?$/,
	/^\/groups\/[^/]+\/videos\/(\d{6,12})\/?$/,
	/^\/(?:showcase|album)\/\d+\/video\/(\d{6,12})\/?$/,
	/^\/ondemand\/[^/]+\/(\d{6,12})\/?$/,
	/^\/manage\/videos\/(\d{6,12})(?:\/([A-Za-z0-9]{6,20}))?\/?$/,
];

function vimeo( url: URL ): Source {
	for ( const pattern of VIMEO_PATHS ) {
		const match = url.pathname.match( pattern );

		if ( ! match ) {
			continue;
		}

		const hash = match[ 2 ] ?? url.searchParams.get( 'h' ) ?? '';

		return {
			kind: 'vimeo',
			id: match[ 1 ],
			hash: /^[A-Za-z0-9]{6,20}$/.test( hash ) ? hash : '',
		};
	}

	return { kind: 'unknown', id: '', hash: '' };
}

/**
 * Does this address give a video rather than audio?
 * @param raw
 */
export function isVideoSource( raw: string ): boolean {
	const source = identify( raw );

	if (
		'youtube' === source.kind ||
		'vimeo' === source.kind ||
		'hls' === source.kind
	) {
		return true;
	}

	return VIDEO.includes( extension( raw.split( '?' )[ 0 ] ) );
}

/**
 * Where, if anywhere, the editor should say something about this address.
 *
 * The rule is about what an author is looking at. Inside the block canvas
 * everything reads as the post — that is what the canvas is for — so a line
 * saying "this is a YouTube video" printed there looks like something that will
 * be published, and reporting a fact the author already knows is not worth that
 * confusion. It belongs in the sidebar with the rest of the block's settings.
 *
 * The exception is an address the player cannot play. That is not a remark
 * about the block, it is a fault in it, and a fault has to be where the eye
 * already is.
 */
export type Placement = 'none' | 'sidebar' | 'canvas';

/**
 * An address without the `s`, on a site that has it.
 *
 * A browser asks for it over https whatever it says, and a station that only
 * answers over http — on a port of its own, most of them — is not heard. It
 * works in every test made from a page without https, which is why it is found
 * out by the visitors.
 * @param raw
 * @param page The address of the page it will be on.
 */
export function isRefused( raw: string, page: string ): boolean {
	try {
		const to = new URL( raw.trim() );
		const from = new URL( page );

		return (
			'http:' === to.protocol &&
			'https:' === from.protocol &&
			// Its own files are there both ways.
			to.hostname !== from.hostname
		);
	} catch {
		return false;
	}
}

export function placement( raw: string ): Placement {
	if ( ! raw.trim() ) {
		return 'none';
	}

	const kind = identify( raw ).kind;

	if ( 'youtube' === kind || 'vimeo' === kind ) {
		return 'sidebar';
	}

	// A file or a stream needs no remark at all: it is the ordinary case and
	// the preview underneath is about to show it working.
	return 'file' === kind || 'hls' === kind ? 'none' : 'canvas';
}

/**
 * Which of the shared control toggles mean anything for this medium.
 *
 * The block's Controls panel was generated straight from the preset override
 * map, which describes an audio player, so a video block offered "Show
 * thumbnail" — a field the video layout never renders, because a video's still
 * is the poster and has its own control — and the Colours panel offered a
 * waveform colour and a played-portion colour for a picture that has no
 * waveform. Switches that do nothing are worse than missing ones: they are a
 * promise the player does not keep.
 *
 * `sticky` used to be listed here, because the audio version of it — a bar
 * across the foot of the window — laid a whole sixteen-by-nine picture across
 * the bottom of the screen. It is offered again now that a video detaches as a
 * card in a corner, keeping its shape, with a way to send it away.
 */
const AUDIO_ONLY = [ 'show_thumbnail', 'show_artist' ];

/*
 * `controlColor` paints the small icons beside an audio waveform. A video's
 * icons sit on the bar over the picture and follow the video's own control
 * colour instead, so showing this one on a video block would be a swatch that
 * changes nothing.
 */
const AUDIO_ONLY_COLOURS = [
	'waveColor',
	'waveProgress',
	'metaColor',
	'controlColor',
];

/*
 * And the other direction. The control bar, the buttons on it and the subtitle
 * colour only exist over a picture; offering them beside a waveform is a swatch
 * that paints nothing.
 */
const VIDEO_ONLY_COLOURS = [
	'videoChromeColor',
	'videoControlColor',
	'videoProgressColor',
	'videoCaptionColor',
];

export function controlApplies( key: string, isVideo: boolean ): boolean {
	return ! isVideo || ! AUDIO_ONLY.includes( key );
}

export function colourApplies( attribute: string, isVideo: boolean ): boolean {
	return isVideo
		? ! AUDIO_ONLY_COLOURS.includes( attribute )
		: ! VIDEO_ONLY_COLOURS.includes( attribute );
}
