<?php
/**
 * What happens when things go wrong, or out of order.
 *
 * A file that is not there, a player taken out of the page and put back, a
 * press before the length is known, a station that never ends, and a list
 * that moves on while the waveform of the track before is still being
 * measured. Each of these left a player that looked healthy and was not, so
 * each is played through here in a browser, with real files.
 */

require __DIR__ . '/bootstrap.php';

use ImaginaPlayer\Render\PlayerRenderer;
use ImaginaPlayer\Render\PlaylistRenderer;

$root     = dirname( __DIR__ );
$failures = 0;

function check( string $label, bool $ok, string $detail = '' ): void {
	global $failures;
	if ( ! $ok ) { $failures++; }
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : "  [{$detail}]" ) . PHP_EOL;
}

$browser = '';

foreach ( array_merge( array( (string) getenv( 'CHROMIUM_BIN' ) ), glob( '/opt/pw-browsers/chromium-*/chrome-linux*/chrome' ) ?: array(), glob( '/opt/pw-browsers/chromium_headless_shell-*/chrome*linux*/{headless_shell,chrome-headless-shell}', GLOB_BRACE ) ?: array() ) as $candidate ) {
	if ( '' === $browser && '' !== $candidate && is_executable( $candidate ) ) {
		$browser = (string) $candidate;
	}
}

if ( '' === $browser ) {
	echo 'SKIP  no Chromium found; the page was not opened' . PHP_EOL;
	exit( 0 );
}

$workdir = $root . '/build/.recovery-test';

if ( ! is_dir( $workdir ) ) {
	mkdir( $workdir, 0777, true );
}

foreach ( (array) glob( $root . '/build/*.{js,css}', GLOB_BRACE ) as $asset ) {
	copy( (string) $asset, $workdir . '/' . basename( (string) $asset ) );
}

/** A tone as an 8 kHz WAV, which every build of Chromium can decode. */
function tone( int $seconds, int $pitch ): string {
	$rate = 8000;
	$data = '';

	for ( $i = 0; $i < $rate * $seconds; $i++ ) {
		$data .= pack( 'v', (int) ( 12000 * sin( 2 * M_PI * $pitch * $i / $rate ) ) & 0xFFFF );
	}

	return 'RIFF' . pack( 'V', 36 + strlen( $data ) ) . 'WAVEfmt ' . pack( 'VvvVVvv', 16, 1, 1, $rate, $rate * 2, 2, 16 ) . 'data' . pack( 'V', strlen( $data ) ) . $data;
}

file_put_contents( $workdir . '/uno.wav', tone( 4, 220 ) );
file_put_contents( $workdir . '/dos.wav', tone( 8, 440 ) );

/** Files on this disk rather than on a site that does not exist. */
$local = static fn( string $html ): string => str_replace(
	array( 'https://example.test/wp-content/uploads/', 'https:\/\/example.test\/wp-content\/uploads\/' ),
	'./',
	$html
);

$player = static fn( array $atts ): string => $local( ( new PlayerRenderer() )->render( $atts ) );
$files  = 'https://example.test/wp-content/uploads/';

$missing = $player( array( 'src' => $files . 'no-esta.mp3', 'title' => 'No está' ) );
$moved   = $player( array( 'src' => $files . 'uno.wav', 'title' => 'Movido' ) );
$early   = $player( array( 'src' => $files . 'dos.wav', 'title' => 'Antes de tiempo', 'preload' => 'none' ) );
$station = $player( array( 'src' => $files . 'uno.wav', 'title' => 'Emisora' ) );
$list    = $local(
	( new PlaylistRenderer() )->render(
		array(
			'items'  => array(
				array( 'src' => $files . 'uno.wav', 'title' => 'Uno' ),
				array( 'src' => $files . 'dos.wav', 'title' => 'Dos' ),
			),
			'layout' => 'list',
			'download' => true,
		)
	)
);

preg_match( '/data-imagina-playlist="([^"]*)"/', $list, $m );
$tracks = (array) json_decode( html_entity_decode( $m[1] ?? '', ENT_QUOTES ), true );

echo '# What a list tells the browser' . PHP_EOL;

check( 'each track carries its own grant to store its waveform', '' !== ( $tracks[0]['peaksToken'] ?? '' ) && ( $tracks[0]['peaksToken'] ?? '' ) !== ( $tracks[1]['peaksToken'] ?? '' ), (string) wp_json_encode( $tracks ) );

$page = <<<HTML
<!doctype html><html><head><meta charset="utf-8">
<link rel="stylesheet" href="./style-frontend.css">
</head><body style="width:640px">
<div id="missing">{$missing}</div>
<div id="moved">{$moved}</div>
<div id="early">{$early}</div>
<div id="station">{$station}</div>
<div id="list">{$list}</div>
<script>
window.imaginaPlayer = { restUrl: 'https://rest.test', lazyInit: false, maxComputeBytes: 5000000, assetUrl: './', i18n: { failed: 'No se pudo', retry: 'Reintentar' } };

// A station's length is infinite, and says so when its headers arrive.
var station = document.querySelector('#station .imgp__media');
Object.defineProperty(station, 'duration', { get: function () { return Infinity; } });

// The site: slow to answer about the first track, and with nothing stored.
window.__measured = [];
window.__stored = [];
window.fetch = function (url, options) {
	url = String(url);
	options = options || {};

	if (url.indexOf('https://rest.test/peaks') === 0) {
		if (options.method === 'POST') {
			window.__stored.push(JSON.parse(options.body));

			return Promise.resolve(new Response('{}'));
		}

		return new Promise(function (done) {
			setTimeout(function () { done(new Response('{"peaks":null}')); }, 700);
		});
	}

	var name = url.split('/').pop();
	if (options.method === 'HEAD') {
		return Promise.resolve(new Response('', { headers: { 'content-length': '1000' } }));
	}
	window.__measured.push(name);

	return new Promise(function (done, fail) {
		var ask = new XMLHttpRequest();
		ask.open('GET', url);
		ask.responseType = 'arraybuffer';
		ask.onload = function () { done(new Response(ask.response)); };
		ask.onerror = fail;
		ask.send();
	});
};
</script>
<script src="./frontend.js"></script>
<script>
function wait(ms) { return new Promise(function (done) { setTimeout(done, ms); }); }
/*
 * The clock here is a virtual one, which runs on while a file is still being
 * read. A request stops it, so each turn of this waits a real moment.
 */
async function until(ready) {
	for (var i = 0; i < 400 && !ready(); i++) {
		await new Promise(function (done) {
			var ask = new XMLHttpRequest();
			ask.open('GET', './dos.wav?' + i);
			ask.onloadend = done;
			ask.send();
		});
		await wait(5);
	}
}
function el(where) { return document.querySelector(where); }

async function run() {
	var out = {};

	// --- A list that moves on at once -------------------------------------
	await wait(200);
	document.querySelectorAll('#list .imgp-playlist__link')[1].click();
	out.title = el('#list .imgp__title') ? el('#list .imgp__title').textContent : null;
	out.download = el('#list .imgp__download') ? el('#list .imgp__download').getAttribute('href') : null;
	out.track = el('#list .imgp').dataset.track;
	await wait(1500);
	await until(function () { return window.__stored.length > 0; });
	await wait(300);

	// --- A file that is not there -----------------------------------------
	var gone = el('#missing .imgp');
	out.quietBefore = !gone.querySelector('.imgp__trouble');
	gone.querySelector('.imgp__play').click();
	await until(function () { return gone.querySelector('.imgp__trouble'); });
	await wait(200);
	var note = gone.querySelector('.imgp__trouble');
	out.note = note ? note.textContent : null;
	out.role = note ? note.getAttribute('role') : null;
	out.notes = gone.querySelectorAll('.imgp__trouble').length;
	out.seen = note ? note.getBoundingClientRect().height : 0;
	out.pressed = gone.querySelector('.imgp__play').getAttribute('aria-pressed');

	// The file is there after all.
	if (note) {
		var media = gone.querySelector('.imgp__media');
		note.querySelector('button').click();
		out.focus = document.activeElement === gone.querySelector('.imgp__play');
		await until(function () { return gone.querySelector('.imgp__trouble'); });
		out.again = !!gone.querySelector('.imgp__trouble');
		media.dispatchEvent(new Event('playing'));
		out.cleared = !gone.querySelector('.imgp__trouble') && !gone.classList.contains('has-error');
	}

	// --- Taken out of the page and put back -------------------------------
	var home = el('#moved');
	var moved = home.querySelector('.imgp');
	moved.remove();
	await wait(100);
	home.append(moved);
	await wait(300);
	var element = moved.querySelector('.imgp__media');
	var plays = 0;
	var pauses = 0;
	var play = element.play.bind(element);
	var pause = element.pause.bind(element);
	element.play = function () { plays++; return play(); };
	element.pause = function () { pauses++; pause(); };
	moved.querySelector('.imgp__play').click();
	await until(function () { return moved.classList.contains('is-playing'); });
	await wait(300);
	out.plays = plays;
	out.pauses = pauses;
	out.playing = moved.classList.contains('is-playing');
	out.canvases = moved.querySelectorAll('.imgp__layer, .imgp__trouble').length;
	element.pause();

	// --- A press before the length is known -------------------------------
	var early = el('#early .imgp');
	var seek = early.querySelector('.imgp__seek');
	var box = seek.getBoundingClientRect();
	out.lengthBefore = early.querySelector('.imgp__media').readyState;
	Element.prototype.setPointerCapture = function () {};
	['pointerdown', 'pointerup'].forEach(function (type) {
		seek.dispatchEvent(new PointerEvent(type, { bubbles: true, pointerId: 1, button: 0, clientX: box.left + box.width / 2, clientY: box.top + 5 }));
	});
	await until(function () { return early.querySelector('.imgp__media').currentTime > 0; });
	out.landed = early.querySelector('.imgp__media').currentTime;

	// --- A station --------------------------------------------------------
	await until(function () { return el('#station .imgp').classList.contains('is-live'); });
	var live = el('#station .imgp');
	out.live = live.classList.contains('is-live');
	out.preload = station.preload;
	out.connected = station.networkState === 2 || station.readyState > 0;

	out.measured = window.__measured;
	out.stored = window.__stored.map(function (s) { return { token: s.token, duration: Math.round(s.duration), count: s.peaks.length }; });
	out.flagged = document.documentElement.classList.contains('imgp-js');

	var pre = document.createElement('pre');
	pre.textContent = 'RESULT:' + JSON.stringify(out);
	document.body.appendChild(pre);
}
run().catch(function (error) {
	var pre = document.createElement('pre');
	pre.textContent = 'RESULT:' + JSON.stringify({ error: String(error && error.stack) });
	document.body.appendChild(pre);
});
</script>
</body></html>
HTML;

// The same markup when the script never arrives, and what it measures on the
// way there.
$bare = <<<HTML
<!doctype html><html><head><meta charset="utf-8">
<link rel="stylesheet" href="./style-frontend.css">
</head><body style="width:640px"><div id="moved">{$moved}</div><p id="under">Lo que sigue</p>
<script>
var out = { at: [document.querySelector('.imgp__media').getBoundingClientRect().height, getComputedStyle(document.querySelector('.imgp__media')).visibility] };
setTimeout(function () {
	out.after = [document.querySelector('.imgp__media').getBoundingClientRect().height, getComputedStyle(document.querySelector('.imgp__media')).visibility];
	var pre = document.createElement('pre');
	pre.textContent = 'RESULT:' + JSON.stringify(out);
	document.body.appendChild(pre);
}, 7000);
</script></body></html>
HTML;

file_put_contents( $workdir . '/page.html', $page );
file_put_contents( $workdir . '/bare.html', $bare );

$visit = static function ( string $name ) use ( $browser, $workdir ): array {
	$dom = (string) shell_exec(
		sprintf(
			'%s --headless=new --no-sandbox --disable-gpu --allow-file-access-from-files --autoplay-policy=no-user-gesture-required --window-size=900,1400 --virtual-time-budget=14000 --dump-dom %s 2>/dev/null',
			escapeshellarg( $browser ),
			escapeshellarg( 'file://' . $workdir . '/' . $name )
		)
	);

	return preg_match( '/RESULT:(\{.*?\})<\/pre>/s', $dom, $found ) ? (array) json_decode( html_entity_decode( $found[1] ), true ) : array( 'error' => 'no result' );
};

$r = $visit( 'page.html' );
$b = $visit( 'bare.html' );

exec( 'rm -rf ' . escapeshellarg( $workdir ) );

$show = static fn( string ...$keys ): string => (string) wp_json_encode( array_map( static fn( string $key ) => $r[ $key ] ?? null, $keys ) );

check( 'the page ran', ! isset( $r['error'] ), (string) ( $r['error'] ?? '' ) );

echo PHP_EOL . '# A file that is not there' . PHP_EOL;

check( 'nothing is said to somebody who has not pressed play', true === ( $r['quietBefore'] ?? null ) );
check( 'pressing it says so, with a way to try again', 'No se pudoReintentar' === ( $r['note'] ?? '' ), $show( 'note' ) );
check( 'out loud, and once', 'alert' === ( $r['role'] ?? '' ) && 1 === ( $r['notes'] ?? 0 ), $show( 'role', 'notes' ) );
check( 'on the screen', ( $r['seen'] ?? 0 ) > 20, $show( 'seen' ) );
check( 'and the button no longer says it is playing', 'true' !== ( $r['pressed'] ?? '' ), $show( 'pressed' ) );
check( 'trying again leaves the keyboard on the play button', true === ( $r['focus'] ?? null ) );
check( 'says it again if it fails again', true === ( $r['again'] ?? null ) );
check( 'and goes when it plays', true === ( $r['cleared'] ?? null ) );

echo PHP_EOL . '# Taken out of the page and put back' . PHP_EOL;

check( 'one press plays it once', 1 === ( $r['plays'] ?? 0 ) && 0 === ( $r['pauses'] ?? -1 ) && true === ( $r['playing'] ?? null ), $show( 'plays', 'pauses', 'playing' ) );

echo PHP_EOL . '# A press before the length is known' . PHP_EOL;

check( 'lands where it was pressed', 0 === ( $r['lengthBefore'] ?? -1 ) && abs( ( $r['landed'] ?? 0 ) - 4 ) < 0.2, $show( 'lengthBefore', 'landed' ) );

echo PHP_EOL . '# A station nobody is listening to' . PHP_EOL;

check( 'is known for one, and let go of', true === ( $r['live'] ?? null ) && 'none' === ( $r['preload'] ?? '' ) && false === ( $r['connected'] ?? null ), $show( 'live', 'preload', 'connected' ) );

echo PHP_EOL . '# A list that moves on while a waveform is being looked for' . PHP_EOL;

check( 'the player says the new track', 'Dos' === ( $r['title'] ?? '' ) && '2' === ( $r['track'] ?? '' ), $show( 'title', 'track' ) );
check( 'and its download is the new track’s file', null === ( $r['download'] ?? null ) || str_ends_with( (string) $r['download'], 'dos.wav' ), $show( 'download' ) );

$expected = array(
	'uno.wav' => array( $tracks[0]['peaksToken'] ?? '-', 4 ),
	'dos.wav' => array( $tracks[1]['peaksToken'] ?? '-', 8 ),
);
$stored   = (array) ( $r['stored'] ?? array() );

check( 'one file is measured for the whole page, not every one on it', 1 === count( (array) ( $r['measured'] ?? array() ) ), $show( 'measured' ) );
check(
	'and stored under the name of the file that was measured',
	1 === count( $stored ) && array( $stored[0]['token'], $stored[0]['duration'] ) === ( $expected[ $r['measured'][0] ?? '' ] ?? null ),
	$show( 'measured', 'stored' )
);

echo PHP_EOL . '# The browser’s own controls' . PHP_EOL;

check( 'the script says it is there', true === ( $r['flagged'] ?? null ) );
check( 'they take no room while it is on its way', 0 === (int) ( $b['at'][0] ?? -1 ) && 'hidden' === ( $b['at'][1] ?? '' ), (string) wp_json_encode( $b ) );
check( 'and come back when it never arrives', ( $b['after'][0] ?? 0 ) > 30 && 'visible' === ( $b['after'][1] ?? '' ), (string) wp_json_encode( $b ) );

echo PHP_EOL . ( $failures ? "{$failures} FAILURE(S)" : 'All checks passed.' ) . PHP_EOL;
exit( $failures ? 1 : 0 );
