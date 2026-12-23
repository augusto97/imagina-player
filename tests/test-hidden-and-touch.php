<?php
/**
 * What is hidden is hidden, a thumb can move the page, and a form that has
 * been answered stays answered.
 *
 * Three reports from phones, all of them invisible to a test that reads the
 * markup: the server marked the overlays of an audio player `hidden` and a
 * rule with one class more put them all on screen from the first moment; the
 * waveform refused to let the page be scrolled from it; and in a browser that
 * keeps nothing, a gate came back the moment it was answered. So this asks a
 * browser, with storage taken away from it.
 */

require __DIR__ . '/bootstrap.php';

use ImaginaPlayer\Render\PlayerRenderer;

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

$workdir = $root . '/build/.hidden-test';

if ( ! is_dir( $workdir ) ) {
	mkdir( $workdir, 0777, true );
}

foreach ( (array) glob( $root . '/build/*.{js,css}', GLOB_BRACE ) as $asset ) {
	copy( (string) $asset, $workdir . '/' . basename( (string) $asset ) );
}

$markup = ( new PlayerRenderer() )->render(
	array(
		'src'    => 'https://cdn.example.com/episodio.mp3',
		'title'  => 'Episodio',
		'layers' => array(
			array( 'type' => 'cta', 'at' => 50, 'title' => 'Mitad', 'button' => 'Ver', 'url' => 'https://e.test/', 'skip' => true ),
			array( 'type' => 'email', 'at' => 80, 'title' => 'Correo', 'button' => 'Enviar', 'skip' => true ),
		),
	)
);

$page = <<<HTML
<!doctype html><html><head><meta charset="utf-8">
<link rel="stylesheet" href="./style-frontend.css">
</head><body><div style="width:640px">{$markup}</div>
<script>
Object.defineProperty(window, 'localStorage', { get: function () { throw new DOMException('denied', 'SecurityError'); } });
window.imaginaPlayer = { restUrl: '', lazyInit: false, maxComputeBytes: 0, assetUrl: './', i18n: {} };
</script>
<script src="./frontend.js"></script>
<script>
var media = document.querySelector('.imgp__media');
var clock = 0;
Object.defineProperty(media, 'duration', { get: function () { return 200; }, configurable: true });
Object.defineProperty(media, 'currentTime', { get: function () { return clock; }, set: function (v) { clock = v; }, configurable: true });
media.play = function () { return Promise.resolve(); };
media.pause = function () {};

// On the screen, not merely without the attribute.
function visible() {
	return Array.prototype.filter.call(document.querySelectorAll('.imgp__layer'), function (el) {
		return el.getBoundingClientRect().height > 0;
	}).length;
}
function at(seconds) { clock = seconds; media.dispatchEvent(new Event('timeupdate')); return visible(); }
function pointer(type, x) {
	var seek = document.querySelector('.imgp__seek');
	var box = seek.getBoundingClientRect();
	seek.dispatchEvent(new PointerEvent(type, { bubbles: true, pointerId: 1, pointerType: 'touch', button: 0, clientX: box.left + box.width * x, clientY: box.top + 5 }));
}

setTimeout(function () {
	var report = { idle: visible(), touch: getComputedStyle(document.querySelector('.imgp__seek')).touchAction };

	Element.prototype.setPointerCapture = function () {};
	at(20);
	pointer('pointerdown', 0.75);
	pointer('pointercancel', 0.75);
	report.cancelled = clock;
	report.scrubbing = document.querySelector('.imgp').classList.contains('is-scrubbing');
	pointer('pointerdown', 0.25);
	pointer('pointerup', 0.25);
	report.released = clock;

	report.half = at(100);
	document.querySelector('.imgp__layer:not([hidden]) .imgp__layer-close').click();
	report.closed = visible();
	report.next = at(101);
	report.gate = at(160);

	var pre = document.createElement('pre');
	pre.textContent = 'RESULT:' + JSON.stringify(report);
	document.body.appendChild(pre);
}, 1300);
</script>
</body></html>
HTML;

$file = $workdir . '/page.html';
file_put_contents( $file, $page );

$dom = (string) shell_exec(
	sprintf(
		'%s --headless=new --no-sandbox --disable-gpu --window-size=900,1000 --virtual-time-budget=9000 --dump-dom %s 2>/dev/null',
		escapeshellarg( $browser ),
		escapeshellarg( 'file://' . $file )
	)
);

exec( 'rm -rf ' . escapeshellarg( $workdir ) );

if ( ! preg_match( '/RESULT:(\{.*?\})</s', $dom, $matches ) ) {
	check( 'the page reported', false, 'no result' );
	echo PHP_EOL . "{$failures} FAILURE(S)" . PHP_EOL;
	exit( 1 );
}

$report = (array) json_decode( $matches[1], true );
$seen   = static fn( string $key ): string => $key . ' ' . wp_json_encode( $report[ $key ] ?? null );

echo '# The overlays of an audio player' . PHP_EOL;
check( 'none is on screen before its moment', 0 === $report['idle'], $seen( 'idle' ) );
check( 'the offer comes up at half way', 1 === $report['half'], $seen( 'half' ) );
check( 'closing it takes it away', 0 === $report['closed'], $seen( 'closed' ) );
check( 'and it stays away, in a browser that keeps nothing', 0 === $report['next'], $seen( 'next' ) );
check( 'while the next one still comes', 1 === $report['gate'], $seen( 'gate' ) );

echo PHP_EOL . '# A thumb on the waveform' . PHP_EOL;
check( 'up and down belongs to the page', 'pan-y' === $report['touch'], $seen( 'touch' ) );
check( 'a gesture the browser took back moves nothing', 20 === $report['cancelled'] && ! $report['scrubbing'], $seen( 'cancelled' ) );
check( 'one that ends on the waveform does', 50 === $report['released'], $seen( 'released' ) );

echo PHP_EOL . ( $failures ? "{$failures} FAILURE(S)" : 'All checks passed.' ) . PHP_EOL;
exit( $failures ? 1 : 0 );
