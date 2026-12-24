<?php
/**
 * What a page actually downloads.
 *
 * The claim this plugin makes over its competitors is weight: 20 KB against
 * Presto's 374 KB of hls.js alone and FluentPlayer's 1.5 MB. A claim like that
 * is worth nothing unless something fails when it stops being true, so this
 * pins it.
 *
 * The subtle failure it exists to catch: turning the video module's dynamic
 * `import()` into a plain one. Nothing breaks, no test of behaviour notices,
 * and every audio-only page in the world silently starts paying for video code
 * it will never run. Verified by doing exactly that — the bundle grew and the
 * separate chunk disappeared.
 */

$plugin = dirname( __DIR__ ) . '/';

$failures = 0;
function check( string $label, bool $ok, string $detail = '' ): void {
	global $failures;
	if ( ! $ok ) { $failures++; }
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : "  [{$detail}]" ) . PHP_EOL;
}

function kb( string $file ): float {
	return round( (int) filesize( $file ) / 1024, 1 );
}

$core  = $plugin . 'build/frontend.js';
$video = $plugin . 'build/imagina-video.js';
$glue  = $plugin . 'build/imagina-hls-glue.js';
$layers   = $plugin . 'build/imagina-layers.js';
$playlist = $plugin . 'build/imagina-playlist.js';
$course   = $plugin . 'build/imagina-course.js';
$extras   = $plugin . 'build/imagina-extras.js';
$sources  = $plugin . 'build/imagina-sources.js';
$stats    = $plugin . 'build/imagina-stats.js';
$playing  = $plugin . 'build/imagina-playing.js';
$radio    = $plugin . 'build/imagina-radio.js';
$compute  = $plugin . 'build/imagina-compute.js';
$reading    = $plugin . 'build/imagina-reading.js';
$transcript = $plugin . 'build/imagina-transcript.js';
$hls   = $plugin . 'build/imagina-hls.js';
$css   = $plugin . 'build/style-frontend.css';

check( 'the front-end bundle is built', is_readable( $core ) );

/*
 * Budgets, not measurements. Each is comfortably above today's size so that
 * ordinary work does not trip it, and far enough below the competition that
 * the claim survives. Raise one deliberately, in a commit that says why.
 */
$budgets = array(
	/*
	 * Raised from 26.0 in 1.51.0 by six hundred bytes: the listener's speed
	 * remembered across the site, the "more" button that fetches its menu
	 * on the first press, and the two new chunks' entries in the loader's
	 * map. The compressed budget below, the readme's figure, did not move.
	 */
	/*
	 * And to 28.0 in 1.60.0: the volume button follows whatever changed the
	 * volume, the speed button is named with its speed, and the loader for
	 * the chunk that reads transcripts and chapters. The compressed budget
	 * did not move.
	 */
	/*
	 * And to 29.0 in 1.61.0: a station that drops is not one that has
	 * ended, and the loaders for the chunk that dials it again and for the
	 * one that tells the phone and the page what plays.
	 */
	'the core bundle' => array( $core, 29.0 ),
	/*
	 * Raised from 14.0 in 1.43.0, deliberately: the bar gained a gear with a
	 * speed list and a link to the current moment, and the chapter segments
	 * gained a tip naming the one under the pointer. Only a page with a
	 * video pays for this chunk, and the core it is kept out of is the
	 * figure the readme claims.
	 */
	/*
	 * And to 18.0 in 1.46.0, for keyboard access to the bar's menus — the
	 * arrows walk a list, Escape hands focus back, a second button swaps
	 * its list in — and the controls that a tap shows and hides on a phone.
	 * The sticky player and the visitor-side waveform measurement left the
	 * core for chunks of their own in the same release.
	 */
	/*
	 * And to 19.0 in 1.48.0, for the one-row bar on a phone: the bar's and
	 * the picture's heights measured so subtitles, menus and the toast clear
	 * the controls, the gear offering whatever the narrow bar cannot show,
	 * and a tap on a playing picture that brings the controls back instead
	 * of pausing.
	 */
	/*
	 * And to 20.5 in 1.52.0: the gear's second lists share one way back, and
	 * gained the soundtrack — a dubbing, or a stream's own languages — and
	 * the loader for the chunk that switches qualities and keeps a
	 * soundtrack in step with the picture, which is not in here.
	 */
	/*
	 * And to 21.0 in 1.59.0, for three lines: the subtitles of a protected
	 * video ask for the chunk that renews their links.
	 */
	'the video chunk' => array( $video, 21.0 ),
	'the HLS glue'    => array( $glue, 6.0 ),
	'the layer chunk' => array( $layers, 8.0 ),
	'the playlist'    => array( $playlist, 6.0 ),
	// Fetched only by a playlist marked as a course, and only by the "more"
	// button of an audio player the first time it is pressed.
	'the course chunk' => array( $course, 6.0 ),
	'the more menu'    => array( $extras, 7.0 ),
	// Fetched only by a video with other qualities or soundtracks.
	'the qualities and soundtracks' => array( $sources, 6.0 ),
	// Fetched by a player's first play, on a site that counts plays.
	'the play counter' => array( $stats, 3.0 ),
	// Fetched by a player's first play: a phone's locked screen, the page's
	// events and its analytics.
	'the lock screen and events' => array( $playing, 4.0 ),
	// Fetched only by a radio station.
	'the station chunk'          => array( $radio, 4.5 ),
	// Fetched only by a player with a transcript or, in audio, chapters; and
	// the lines to press only when the transcript is opened.
	'the reading chunk'    => array( $reading, 4.0 ),
	'the transcript chunk' => array( $transcript, 5.0 ),
	/*
	 * Raised from 24.0 in 1.15.0, deliberately. The stylesheet gained a block
	 * that restates, for the elements this player owns, the handful of
	 * properties a theme has any business setting on a button or a frame of its
	 * own — a page of near-identical `!important` declarations that exists
	 * because a theme was painting the video. It is about two kilobytes of
	 * source and almost nothing on the wire, which is why the compressed budget
	 * below is the one that matters.
	 *
	 * Raised again to 30.0 in 1.19.0, when the control colours stopped being
	 * literals — `rgb(255 255 255 / 30%)` became a `color-mix()` on a custom
	 * property, four times over, which is longer to write and identical to
	 * send. A budget raised every release is not a budget, so the compressed
	 * figure below was tightened in the same commit: the loose proxy loosens,
	 * the number a visitor actually pays gets stricter.
	 *
	 * Raised to 33.0 in 1.43.0 with five new pieces of interface — the
	 * segmented bar and its tip, the resume chip, the toast and the
	 * timestamp pill — and the compressed figure below raised with it,
	 * by the same half kilobyte they weigh on the wire.
	 *
	 * And to 38.0 in 1.44.0: decorations over the picture at nine places, a
	 * hotspot with its label, and the transcript panel with its list. Two
	 * features' worth of interface, on the wire under a kilobyte.
	 *
	 * And to 42.0 in 1.45.0, for the three video playlist layouts. The
	 * stylesheet is one file for every player on purpose — the block
	 * editor's preview inlines it, and a chunk's own stylesheet would be
	 * fetched from the plugin's address, which some hosts refuse to a
	 * sandboxed frame — so it carries the playlist even where there is
	 * none. Splitting it is the next saving worth making, once the preview
	 * can inline a chunk's stylesheet as it inlines its script.
	 *
	 * And to 54.0 in 1.48.0, the largest single step, for the visual audit:
	 * the one-row video bar with its title over the picture and its menus
	 * fitted to the picture, the factory colours' dark set, logical
	 * properties for right-to-left pages, forty-four-pixel touch targets,
	 * the theme defence extended to the playlist and the timestamp buttons,
	 * numbered tracks, and print styles. About one and a half kilobytes on
	 * the wire.
	 */
	/*
	 * And to 56.0 in 1.50.0 for two features: the locked player's offer and
	 * the viewer's name over the picture. Under half a kilobyte on the wire.
	 */
	/*
	 * And to 58.0 in 1.51.0 for a course's progress, its ticks and its locked
	 * lessons, and the audio player's "more" menu. Written to borrow what was
	 * there — the screen-reader class, the menu of the video's gear, the
	 * audio buttons' own rule — and still four tenths of a kilobyte on the
	 * wire, which is why the compressed budget below moves with it.
	 */
	/*
	 * And to 60.0 in 1.57.0, for the visual audit: the one-line skins' times
	 * either side of the line, the call to action's filled button, the
	 * current card marked on its picture, a course's progress across the top,
	 * subtitles with a floor on a phone, two-line titles on a phone, and the
	 * rules that put the card's small cover and a caption's size back past
	 * the ones that had been winning. A quarter of a kilobyte on the wire.
	 */
	/*
	 * And to 62.0 in 1.58.1, for the play-button-only skin's look: three
	 * sizes from one variable, a rounded square, a square, an outline, the
	 * icon's own colour, words beside the icon, and a ring or a breathing
	 * edge while a station connects. Plus the rule that stops a block
	 * theme's focus ring showing after a click.
	 */
	/*
	 * And to 66.0 in 1.59.0: the message a player shows when it cannot play,
	 * in each of the three places it has room for one, and the space a
	 * player keeps from the first paint so that the page does not jump.
	 */
	/*
	 * And to 68.0 in 1.60.0, for high contrast: a browser drawing with the
	 * system's colours drops every background, and the seek line, what has
	 * been played of it and the chapters' marks were nothing else. With it,
	 * the audio's chapters, and questions that scroll on a short picture.
	 */
	/*
	 * And to 70.0 in 1.61.0, for what a radio station shows in place of a
	 * bar: that it is live, three small bars that move, and the song. The
	 * compressed budget did not move.
	 */
	/*
	 * And to 72.5 in 1.66.0, for a pass over everything added since 1.58 with
	 * an eye to how it looks: the blank cover, the bars of the track that is
	 * playing, the notice of what cannot be played, the volume filled up to
	 * where it is, and a card laid out for a phone. The compressed budget
	 * moves with it.
	 */
	'the stylesheet'  => array( $css, 72.5 ),
);

foreach ( $budgets as $label => $budget ) {
	[ $file, $limit ] = $budget;

	if ( ! is_readable( $file ) ) {
		check( $label . ' exists', false, $file );
		continue;
	}

	$size = kb( $file );

	check(
		sprintf( '%s is within its budget (%.1f KB of %.1f KB)', $label, $size, $limit ),
		$size <= $limit
	);
}

/*
 * And the numbers a visitor actually pays. Every server sends these compressed,
 * so the source size above is a proxy — a useful one, because it catches code
 * being added, but a misleading one for anything repetitive. These are the
 * figures the readme claims, pinned so the claim cannot quietly stop being
 * true.
 */
$compressed = array(
	/*
	 * Raised from 8.0 in 1.43.0, and the readme's figure with it. The core
	 * gained the hooks for links to a moment, timestamp buttons and the
	 * "resume from" chip — half a kilobyte of glue that decides whether to
	 * fetch each of those, which live in chunks of their own and cost a
	 * page nothing until it uses them.
	 */
	/*
	 * To 9.5 in 1.59.0, and the readme's figure with it. What a player says
	 * when it cannot play, and the way to try again; coming back to life when
	 * the page moves it; letting go of a live station instead of holding it
	 * open. None of that can wait for a chunk: a chunk is one of the things
	 * that fail to arrive. What could wait went to one, the waveform lookup
	 * and link renewal with it, and the raw figure above did not move.
	 */
	/*
	 * And to 9.7 in 1.61.0, for the station that drops; the readme still says
	 * under ten. The counter's loader left with the rest of what the first
	 * play fetches.
	 */
	'the core bundle' => array( $core, 9.7 ),
	// Tightened from 6.5 in 1.19.0. Today's stylesheet compresses to 5.7 KB,
	// and the raw budget above has now been raised twice; this is the half of
	// the pair that has to hold.
	// Raised to 6.5 in 1.43.0, 7.5 in 1.44.0, 8.0 in 1.45.0 and 10.0 in
	// 1.48.0, with the raw budget above; see there for what to do about it.
	// And to 10.5 in 1.51.0, with the raw one, to 11.0 in 1.57.0 and to
	// 11.5 in 1.58.1. To 12.0 in 1.59.0 and 12.5 in 1.60.0. To 13.0 in
	// 1.63.0, for the offer under a sample, once it shared all it could
	// with the locked player. To 13.7 in 1.66.0, with the raw one.
	'the stylesheet'  => array( $css, 13.7 ),
);

foreach ( $compressed as $label => $budget ) {
	[ $file, $limit ] = $budget;
	$size = round( strlen( (string) gzencode( (string) file_get_contents( $file ), 9 ) ) / 1024, 1 );

	check(
		sprintf( '%s is within its budget compressed (%.1f KB of %.1f KB)', $label, $size, $limit ),
		$size <= $limit
	);
}

/*
 * hls.js gets no byte budget, because its size is not ours to choose and there
 * is no smaller way to play adaptive streaming. What it gets instead is a hard
 * rule about who pays for it, checked below.
 */
echo PHP_EOL . '# Audio pages must not pay for video' . PHP_EOL;

check(
	'the video chrome is a chunk of its own',
	is_readable( $video ),
	'a static import merges it into the core bundle and no behaviour test notices'
);

$core_source = (string) file_get_contents( $core );

// Strings that only exist in the video module. Finding them in the core bundle
// means the chunk was inlined back in.
$video_only = array( 'requestPictureInPicture', 'webkitEnterFullscreen', 'is-chrome-idle' );

// Every optional feature is its own chunk, and none of them may leak into the
// bundle every page loads.
$optional = array(
	'imagina-player-layers'   => $layers,
	'imagina-player-playlist' => $playlist,
	'imagina-player-course:'  => $course,
	'imagina-player:bookmarks:' => $extras,
	'imagina-player:quality'    => $sources,
	'imgp__chapters-now'        => $reading,
	'imgp__cue-match'           => $transcript,
	'sendBeacon'                => $stats,
	'setPositionState'          => $playing,
	'is-reconnecting'           => $radio,
	// Why a waveform was not measured: words only needed once the chunk that
	// measures has loaded, and half a kilobyte of the core until 1.56.0.
	'cross-origin reads'        => $compute,
);

foreach ( $video_only as $needle ) {
	check(
		sprintf( '"%s" is not in the core bundle', $needle ),
		! str_contains( $core_source, $needle )
	);
}

// And the same strings must be somewhere, or the module was gutted rather than
// split — a check that passes for the wrong reason otherwise.
if ( is_readable( $video ) ) {
	$video_source = (string) file_get_contents( $video );

	foreach ( $video_only as $needle ) {
		check(
			sprintf( '"%s" is in the video chunk, where it belongs', $needle ),
			str_contains( $video_source, $needle )
		);
	}
}

foreach ( $optional as $marker => $file ) {
	check(
		sprintf( '"%s" is not in the core bundle', $marker ),
		! str_contains( $core_source, $marker )
	);

	// And it has to be somewhere, or the check above passes because the feature
	// was deleted rather than deferred.
	check(
		sprintf( '"%s" is in its own chunk', $marker ),
		is_readable( $file ) && str_contains( (string) file_get_contents( $file ), $marker )
	);
}

check(
	'the core still knows how to fetch the chunk',
	str_contains( $core_source, 'imagina-video' ),
	'without this the import target is unresolvable at runtime'
);

echo PHP_EOL . '# Only streams pay for the streaming library' . PHP_EOL;

check( 'hls.js is its own chunk', is_readable( $hls ) );

// Internals, not the public event names our own glue legitimately mentions:
// these appear only if the library itself has been inlined.
$hls_only = array( 'levelController', 'fragmentLoader', 'bufferController', 'abrController' );
$others   = array( $core => 'the core bundle', $video => 'the video chunk', $glue => 'the HLS glue' );

foreach ( $others as $file => $label ) {
	if ( ! is_readable( $file ) ) {
		continue;
	}

	$source = (string) file_get_contents( $file );

	foreach ( $hls_only as $needle ) {
		check(
			sprintf( '%s does not contain "%s"', $label, $needle ),
			! str_contains( $source, $needle ),
			'400 KB on every page that has a video is the whole cost of the feature paid by everyone'
		);
	}
}

// Webpack keeps the chunk *name* map in the runtime, which lives in the core
// bundle. That is a handful of bytes, and it is what makes the deferral work.
check(
	'the core runtime knows the chunk names',
	str_contains( $core_source, 'imagina-hls' ) && str_contains( $core_source, 'imagina-video' ),
	'without the map the imports are unresolvable at runtime'
);

echo PHP_EOL . '# No third-party player library crept in' . PHP_EOL;

// The whole architectural position is: our own chrome, no runtime dependency.
// If one of these ever appears it should be a decision, not a diff nobody read.
// Package names, not "video.js": that string is a substring of our own chunk
// filename, and a check that fires on `imagina-video.js` reports a library we
// do not have.
foreach ( array( 'plyr', 'vidstack', 'videojs', 'media-chrome' ) as $library ) {
	check(
		sprintf( 'no %s in the front-end bundle', $library ),
		! str_contains( strtolower( $core_source ), $library )
	);
}

$package = json_decode( (string) file_get_contents( $plugin . 'package.json' ), true );

check(
	'and none in the runtime dependencies',
	empty( $package['dependencies'] ),
	'every byte here ships to every visitor'
);

echo PHP_EOL;
if ( $failures > 0 ) {
	echo "{$failures} check(s) failed." . PHP_EOL;
	exit( 1 );
}
echo 'All checks passed.' . PHP_EOL;
