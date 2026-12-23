<?php
/**
 * Does a YouTube video actually play in this player?
 *
 * The recognition tests say the address is understood and the right markup
 * reaches the page. That is not the same as the thing working, and "the right
 * markup reached the page" is exactly what was true of the broken version.
 *
 * So this drives the real built bundle in a real browser, with YouTube's API
 * replaced by a stand-in that records what it was asked to do. Nothing here
 * talks to Google — that would make the suite depend on a third party being up
 * and on this machine being allowed to reach it — but everything between the
 * play button and `playVideo()` is the code that ships.
 *
 * What it is really checking is the seam: our chrome talks to an element, and a
 * video on YouTube is not an element. If the adapter in between is wrong, the
 * player looks fine and does nothing, which is the failure that was reported.
 */

require __DIR__ . '/bootstrap.php';

use ImaginaPlayer\Render\PlayerRenderer;

$root = dirname( __DIR__ );

$failures = 0;
function check( string $label, bool $ok, string $detail = '' ): void {
	global $failures;
	if ( ! $ok ) { $failures++; }
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : "  [{$detail}]" ) . PHP_EOL;
}

/**
 * The full browser first, and the headless shell only as a fallback.
 *
 * Everything the player paints on a clock tick is scheduled through
 * `requestAnimationFrame`, and the shell composites so rarely that those
 * callbacks can go unrun for the whole session — the clock then reads 0:00 not
 * because the player is broken but because nothing ever painted. The full
 * browser in headless mode produces frames normally.
 */
function find_browser(): string {
	$candidates = array_filter(
		array_merge(
			array( (string) getenv( 'CHROMIUM_BIN' ) ),
			glob( '/opt/pw-browsers/chromium-*/chrome-linux*/chrome' ) ?: array(),
			glob( '/opt/pw-browsers/chromium_headless_shell-*/chrome*linux*/{headless_shell,chrome-headless-shell}', GLOB_BRACE ) ?: array()
		)
	);

	foreach ( $candidates as $candidate ) {
		if ( '' !== $candidate && is_executable( $candidate ) ) {
			return $candidate;
		}
	}

	foreach ( array( 'chromium', 'chromium-browser', 'google-chrome' ) as $name ) {
		$found = trim( (string) shell_exec( 'command -v ' . escapeshellarg( $name ) . ' 2>/dev/null' ) );

		if ( '' !== $found ) {
			return $found;
		}
	}

	return '';
}

$browser = find_browser();

if ( '' === $browser ) {
	echo 'SKIP  no Chromium found; provider playback not driven' . PHP_EOL;
	exit( 0 );
}

$workdir = $root . '/build/.provider-test';

if ( ! is_dir( $workdir ) ) {
	mkdir( $workdir, 0777, true );
}

// The whole build directory, because the provider and video chunks are fetched
// at runtime and have to be next to the bundle that asks for them.
foreach ( (array) glob( $root . '/build/*.{js,css}', GLOB_BRACE ) as $asset ) {
	copy( (string) $asset, $workdir . '/' . basename( (string) $asset ) );
}

$renderer = new PlayerRenderer();

// A call to action half way through, because that is the part of the player
// that has to know where playback is — and where playback is, for a video on
// YouTube, is something only the adapter can say.
$autostart = $renderer->render(
	array(
		'src'      => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
		'title'    => 'Arranca solo',
		'autoplay' => true,
		'muted'    => true,
		'loop'     => true,
	)
);

$html = $renderer->render(
	array(
		'src'    => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
		'title'  => 'Un vídeo de prueba',
		'layers' => array(
			array(
				'type'   => 'cta',
				'at'     => 50,
				'title'  => 'A mitad',
				'button' => 'Ver más',
				'url'    => 'https://example.test/mas',
			),
		),
	)
);

$page = <<<HTML
<!doctype html><html><head><meta charset="utf-8">
<link rel="stylesheet" href="./style-frontend.css">
<style>html,body{margin:0}</style>
</head><body>
{$html}
<div id="autostart">{$autostart}</div>
<script>
/*
 * Stand-in for YouTube's iframe API. It records what it was told to do and
 * reports a clock the test drives by hand, which is the only way to ask "what
 * happens at 50% of a video" without waiting half a video.
 */
window.__calls = [];
window.__ytState = { time: 0, duration: 200 };

window.YT = {
	Player: function (element, options) {
		var self = this;

		window.__calls.push('construct');
		window.__ytOptions = options;

		// A real frame appears here; a div is enough to prove the box was used.
		var frame = document.createElement('iframe');
		frame.className = 'imgp__fake-frame';
		element.appendChild(frame);

		// What the frame was built with. For autoplay and looping that is the
		// whole of it — they are parameters on the frame, not commands sent to
		// it afterwards.
		window.__ytVars = options.playerVars;

		this.playVideo = function () {
			window.__calls.push('play');
			options.events.onStateChange({ data: 1 });
		};
		this.pauseVideo = function () {
			window.__calls.push('pause');
			options.events.onStateChange({ data: 2 });
		};
		this.seekTo = function (s) { window.__calls.push('seek:' + Math.round(s)); window.__ytState.time = s; };
		this.setVolume = function (v) { window.__calls.push('volume:' + Math.round(v)); };
		this.mute = function () { window.__calls.push('mute'); };
		this.unMute = function () { window.__calls.push('unmute'); };
		this.setPlaybackRate = function (r) { window.__calls.push('rate:' + r); };
		this.getCurrentTime = function () { return window.__ytState.time; };
		this.getDuration = function () { return window.__ytState.duration; };
		this.destroy = function () { window.__calls.push('destroy'); };

		window.setTimeout(function () { options.events.onReady({ target: self }); }, 0);
	}
};

window.imaginaPlayer = {
	restUrl: '',
	lazyInit: false,
	maxComputeBytes: 0,
	assetUrl: './',
	i18n: {}
};
</script>
<script src="./frontend.js"></script>
</body></html>
HTML;

$file = $workdir . '/provider.html';

$probe = <<<'JS'
<script>
function report(data) {
	var pre = document.createElement('pre');
	pre.textContent = 'RESULT:' + JSON.stringify(data);
	document.body.appendChild(pre);
}

setTimeout(function () {
	var root = document.querySelector('.imgp');
	var box = document.querySelector('.imgp__embed');
	var out = {
		ytVars: window.__ytVars || null,
		autostarted: (function () {
			var second = document.querySelector('#autostart .imgp');

			return !!second && second.classList.contains('is-playing');
		})(),
		enhanced: root.classList.contains('is-enhanced'),
		// Scoped to this player: the page also holds one that starts by
		// itself, whose frame is supposed to exist already.
		framesBeforePlay: root.querySelectorAll('iframe').length,
		chrome: !!document.querySelector('.imgp__chrome'),
		bigPlay: !!document.querySelector('.imgp__bigplay')
	};

	// Press our own play button, which is the only thing a visitor does.
	document.querySelector('.imgp__play').click();

	setTimeout(function () {
		out.framesAfterPlay = root.querySelectorAll('iframe').length;
		out.callsAfterPlay = window.__calls.slice();
		out.playingClass = root.classList.contains('is-playing');

		// Move YouTube's clock past the half-way mark and let the poll notice.
		window.__ytState.time = 120;

		window.setTimeout(function () {
			out.total = (document.querySelector('.imgp__time--total') || {}).textContent;

			/*
			 * Whether the layer appeared is the honest read of "does the player
			 * know where playback is": the code that decides divides the player's
			 * own currentTime by its own duration, so it showing means both came
			 * from YouTube and arrived intact. The painted clock is not read here
			 * — see the note beside the assertions.
			 */
			var layer = document.querySelector('.imgp__layer');
			out.layerShown = layer ? !layer.hidden : null;

			// Seeking with the keyboard, which goes through the core's own seekTo
			// and out to the provider — once the question is out of the way: the
			// keys do nothing behind it.
			root.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }));
			out.seekBehind = window.__calls.some(function (call) { return 0 === String(call).indexOf('seek:'); });
			(document.querySelector('.imgp__layer-close') || layer).click();
			root.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }));

			window.setTimeout(function () {
				document.querySelector('.imgp__play').click();
				out.callsAtEnd = window.__calls.slice();
				out.boxKept = !!box && box.querySelector('iframe') !== null;

				/*
				 * And now the end, which is where YouTube covers the picture
				 * with a grid of other videos to watch. Playing again, then
				 * putting the clock a tenth of a second short of the duration
				 * — near enough that the next tick would otherwise arrive past
				 * it.
				 */
				document.querySelector('.imgp__play').click();

				/*
				 * Playing, whatever the two presses did: the second player on
				 * this page starts by itself and pauses this one, so which way
				 * a press toggles depends on timing. The clock is only read
				 * while something plays, which is the point of what follows.
				 */
				if (!root.classList.contains('is-playing')) {
					document.querySelector('.imgp__play').click();
				}

				window.setTimeout(function () {
					window.__calls.length = 0;
					window.__ytState.time = window.__ytState.duration - 0.1;

					window.setTimeout(function () {
						out.callsNearEnd = window.__calls.slice();
						// What "ended" looks like from outside: no longer
						// playing, and the playhead back at the start, which is
						// what this player's default does at the end.
						out.stillPlaying = root.classList.contains('is-playing');

						// The same moment in the one set to loop.
						var looping = document.querySelector('#autostart .imgp');
						window.__ytState.time = 5;

						if (!looping.classList.contains('is-playing')) {
							looping.querySelector('.imgp__play').click();
						}

						window.setTimeout(function () {
							window.__calls.length = 0;
							window.__ytState.time = window.__ytState.duration - 0.1;

							window.setTimeout(function () {
								out.loopCalls = window.__calls.slice();
								out.looped = out.loopCalls.join(',').indexOf('seek:0,play') === 0 && out.loopCalls.indexOf('pause') === -1 && looping.classList.contains('is-playing');

								report(out);
							}, 700);
						}, 400);
					}, 700);
				}, 300);
			}, 300);
		}, 600);
	}, 700);
}, 900);
</script>
JS;

file_put_contents( $file, str_replace( '</body></html>', $probe . '</body></html>', $page ) );

$dom = (string) shell_exec(
	sprintf(
		'%s --headless=new --no-sandbox --disable-gpu --window-size=900,700 --virtual-time-budget=14000 --dump-dom %s 2>/dev/null',
		escapeshellarg( $browser ),
		escapeshellarg( 'file://' . $file )
	)
);

exec( 'rm -rf ' . escapeshellarg( $workdir ) );

if ( ! preg_match( '/RESULT:(\{.*?\})</s', $dom, $matches ) ) {
	check( 'the page reported', false, 'no result; the bundle may have thrown' );
	echo PHP_EOL . "{$failures} FAILURE(S)" . PHP_EOL;
	exit( 1 );
}

$r = json_decode( $matches[1], true );

echo PHP_EOL . '# Before anybody presses play' . PHP_EOL;

check( 'the player takes over the markup', true === ( $r['enhanced'] ?? false ) );
check( 'our own chrome is on the picture', true === ( $r['chrome'] ?? false ) );
check( 'and a play button in the middle of it', true === ( $r['bigPlay'] ?? false ) );

/*
 * The reason the frame is not in the markup: an iframe is a request to Google
 * from every visitor who loads the page, watched or not.
 */
check( 'nothing has been requested from the provider yet', 0 === (int) ( $r['framesBeforePlay'] ?? -1 ), (string) ( $r['framesBeforePlay'] ?? '?' ) );

echo PHP_EOL . '# Pressing our play button' . PHP_EOL;

$calls = (array) ( $r['callsAfterPlay'] ?? array() );

check( 'builds the frame', 1 === (int) ( $r['framesAfterPlay'] ?? 0 ), (string) ( $r['framesAfterPlay'] ?? '?' ) );
check( 'inside the box the renderer left for it', true === ( $r['boxKept'] ?? false ) );
check( 'and starts the video', in_array( 'play', $calls, true ), implode( ',', $calls ) );
check( 'the player knows it is playing', true === ( $r['playingClass'] ?? false ) );

echo PHP_EOL . '# While it runs' . PHP_EOL;

check( 'the player learns the length from the provider', '3:20' === ( $r['total'] ?? '' ), (string) ( $r['total'] ?? '' ) );

/*
 * The seam, and the check that would have caught the reported fault. YouTube
 * never volunteers where playback is, so the adapter asks and republishes it as
 * the events the rest of the player already listens for. If any of that is
 * wrong, a layer set to appear half way through never appears — while the
 * player goes on looking perfectly healthy, which is the failure mode that
 * makes this worth a test rather than a glance.
 *
 * The painted clock is deliberately not asserted. It repaints inside
 * `requestAnimationFrame`, and headless Chromium under a virtual clock hands
 * those out so unreliably that the check failed roughly two runs in three with
 * nothing wrong. What is asserted here is the same fact — that the player's own
 * `currentTime` and `duration` follow the provider — read through the one
 * consumer that acts on them without waiting for a frame.
 */
check( 'and knows where playback is: a call to action at 50% appears', true === ( $r['layerShown'] ?? false ) );

$end = (array) ( $r['callsAtEnd'] ?? array() );

check( 'the keys do nothing behind a question', false === ( $r['seekBehind'] ?? null ) );
check( 'seeking from the keyboard reaches the provider', (bool) preg_grep( '/^seek:/', $end ), implode( ',', $end ) );
check( 'and our pause button reaches it too', in_array( 'pause', $end, true ), implode( ',', $end ) );

echo PHP_EOL . '# A block that asked to start by itself' . PHP_EOL;

/*
 * The reported fault. `autoplay`, `muted` and `loop` are printed as attributes
 * on an `<audio>` or `<video>`, and a provider video has neither element — so
 * all three were switches in the block wired to nothing at all. They are frame
 * parameters here, which means they have to be right when the frame is built;
 * there is no sending them afterwards.
 */
$vars = (array) ( $r['ytVars'] ?? array() );

check( 'is built with autoplay on', 1 === (int) ( $vars['autoplay'] ?? 0 ), wp_json_encode( $vars['autoplay'] ?? null ) );
check( 'and muted, which is the only way a browser allows it', 1 === (int) ( $vars['mute'] ?? 0 ), wp_json_encode( $vars['mute'] ?? null ) );

/*
 * Not a frame parameter. YouTube loops a playlist rather than a video, so
 * `loop=1` took a playlist of the one video, and then said it had ended each
 * time round: this player believed it, wound back to where it had stopped and
 * played the last instant again. It goes back to the beginning itself now.
 */
check( 'YouTube is not asked to loop, which it does by saying the video ended', ! isset( $vars['loop'] ) && ! isset( $vars['playlist'] ), wp_json_encode( $vars ) );
check(
	'a looping video goes back to its beginning and carries on',
	true === ( $r['looped'] ?? null ),
	wp_json_encode( $r['loopCalls'] ?? null )
);

check( 'and it is playing without anybody pressing anything', true === ( $r['autostarted'] ?? false ) );

echo PHP_EOL . '# The end, which is where the provider takes the page back' . PHP_EOL;

/*
 * When a YouTube video reaches its end the player covers the picture with a
 * grid of other videos to watch. It is drawn over the picture rather than at
 * the frame's edges, so the crop that hides the title bar cannot touch it, and
 * every tile on it is a way off the page. No parameter turns it off — `rel=0`
 * has only limited it to the same channel since 2018.
 *
 * So playback is stopped a fraction before the end and this player raises
 * `ended` itself.
 */
$near_end = (array) ( $r['callsNearEnd'] ?? array() );

check(
	'playback is stopped before the video can run out',
	in_array( 'pause', $near_end, true ),
	'calls near the end: ' . implode( ', ', $near_end )
);

/*
 * And that it was a real ending rather than just a pause. There is no class
 * that says so — what the rest of the player does at the end is stop playing
 * and rewind — so those are what is checked. If `ended` were never raised the
 * video would sit paused a fraction from the end for ever, with the end-of-
 * video call to action never shown and a playlist never moving on.
 */
check(
	'and it is no longer playing',
	false === ( $r['stillPlaying'] ?? true )
);

check(
	'and the playhead was rewound, which is what this player does at an end',
	in_array( 'seek:0', $near_end, true ),
	'calls near the end: ' . implode( ', ', $near_end )
);

echo PHP_EOL . ( $failures ? "{$failures} FAILURE(S)" : 'All checks passed.' ) . PHP_EOL;
exit( $failures ? 1 : 0 );
