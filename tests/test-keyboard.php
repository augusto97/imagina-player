<?php
/**
 * The player without a mouse, and without seeing it.
 *
 * Driven in a browser with real keys on a file that really plays: where the
 * keyboard is after a question has come and gone, what is said when an
 * address is wrong, and whether a control says what it does now rather than
 * what it did when the page was written.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/browser.php';

use ImaginaPlayer\Render\PlayerRenderer;

$failures = 0;
function check( string $label, bool $ok, string $detail = '' ): void {
	global $failures;
	if ( ! $ok ) { $failures++; }
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : "  [{$detail}]" ) . PHP_EOL;
}

if ( '' === imgp_test_browser() ) {
	echo 'SKIP  no Chromium found; no key was pressed' . PHP_EOL;
	exit( 0 );
}

$root    = dirname( __DIR__ );
$workdir = $root . '/build/.keyboard-test';

wp_mkdir_p( $workdir . '/uploads' );
file_put_contents( $workdir . '/uploads/a.wav', imgp_test_wav() );
file_put_contents( $workdir . '/uploads/a.mp4', imgp_test_wav() );

$at       = 'https://example.test/wp-content/uploads/';
$renderer = new PlayerRenderer();
$gate     = array( 'type' => 'email', 'at' => 1, 'title' => 'Tu correo', 'button' => 'Entrar', 'list' => 'curso', 'thanks' => 'Gracias', 'skip' => false );
$filler   = str_repeat( '<p>Un <a href="#x">enlace</a> de relleno, para que la página sea más alta que la ventana.</p>', 200 );

$audio  = array( 'src' => $at . 'a.wav', 'title' => 'Uno', 'showSpeed' => 'yes', 'showVolume' => 'yes', 'showMore' => 'yes', 'sticky' => 'yes' );
$film   = array( 'src' => $at . 'a.mp4', 'title' => 'Film', 'videoHideAfter' => '1' );

$r = imgp_test_visit(
	$workdir,
	array(
		'gate-film'  => '<main>' . $renderer->render( $film + array( 'layers' => array( $gate ) ) ) . '<a href="#after" id="after">Después</a></main>',
		'gate-audio' => '<main>' . $renderer->render( array( 'src' => $at . 'a.wav', 'title' => 'Uno', 'layers' => array( $gate ) ) ) . '</main>',
		'audio'      => '<main><a href="#before" id="before">Antes</a>' . $renderer->render( $audio ) . $renderer->render( array( 'title' => 'Dos' ) + $audio ) . $filler . '</main>',
		'film'       => '<main>' . $renderer->render( $film ) . '<a href="#after" id="after">Después</a></main>',
	),
	<<<'JS'
const focused = ( page ) => page.evaluate( () => document.activeElement.className || document.activeElement.id || document.activeElement.tagName );
const paused = ( page, nth = 0 ) => page.$$eval( '.imgp__media', ( all, i ) => all[ i ].paused, nth );
const play = ( page, nth = 0 ) => page.$$eval( '.imgp__media', ( all, i ) => all[ i ].play().catch( () => {} ), nth );

const gate = async () => {
	const out = {};
	let answer = 500;
	const page = await open( 'gate-film', { answer: ( route, url ) => /lead$/.test( url.pathname )
		? route.fulfill( { status: answer, contentType: 'application/json', body: 500 === answer ? '{"message":"Ahora no"}' : '{"ok":true}' } )
		: route.fulfill( { status: 404, body: '' } ) } );

	out.bigBefore = await page.getAttribute( '.imgp__bigplay', 'aria-label' );
	await page.focus( '.imgp__bigplay' );
	await page.keyboard.press( 'Enter' );
	await page.waitForSelector( '.imgp__layer--email:not([hidden])', { timeout: 8000 } );
	await sleep( 100 );
	out.stopped = await paused( page );
	out.focusIn = await focused( page );
	out.inert = await page.$eval( '.imgp__chrome', ( chrome ) => chrome.inert );

	const seen = [];

	for ( let i = 0; i < 6; i++ ) {
		await page.keyboard.press( 'Tab' );
		seen.push( await page.evaluate( () => !! document.activeElement.closest( '.imgp__chrome, .imgp__bigplay, .imgp__top' ) ) );
	}

	out.reachedBehind = seen.includes( true );
	await page.focus( '.imgp__layer-input' );
	await page.keyboard.press( 'Enter' );
	out.empty = await page.textContent( '.imgp__layer-error' );
	out.tied = await page.$eval( '.imgp__layer-input', ( input ) => [ input.getAttribute( 'aria-invalid' ), document.getElementById( input.getAttribute( 'aria-describedby' ) )?.className ] );
	await page.keyboard.type( 'ana' );
	out.mended = 0 === await page.locator( '.imgp__layer-error' ).count();
	await page.keyboard.press( 'Enter' );
	out.wrong = await page.textContent( '.imgp__layer-error' );
	await page.keyboard.type( '@example.test' );
	await page.keyboard.press( 'Enter' );
	await page.waitForSelector( '.imgp__layer-error' );
	out.refused = await page.textContent( '.imgp__layer-error' );
	out.refusedAt = await focused( page );
	answer = 200;
	await page.keyboard.press( 'Enter' );
	await page.waitForSelector( '.imgp__layer-thanks:not([hidden])' );
	out.thanksAt = await focused( page );
	await page.waitForSelector( '.imgp__layer--email', { state: 'hidden', timeout: 8000 } );
	await sleep( 150 );
	out.after = await focused( page );
	out.goesOn = ! await paused( page );
	out.released = await page.$eval( '.imgp__chrome', ( chrome ) => ! chrome.inert );
	out.bigPlaying = await page.getAttribute( '.imgp__bigplay', 'aria-label' );
	await page.close();

	return { gate: out };
};

const beside = async () => {
	const out = {};
	const page = await open( 'gate-audio' );

	await page.click( '.imgp__play' );
	await page.waitForSelector( '.imgp__layer--email:not([hidden])', { timeout: 8000 } );
	await sleep( 100 );
	out.reachable = await page.$eval( '.imgp__play', ( button ) => ! button.closest( '[inert]' ) );
	const was = await page.$eval( '.imgp__media', ( media ) => media.currentTime );
	await page.click( '.imgp__play' );
	await sleep( 500 );
	out.held = await paused( page );
	out.moved = await page.$eval( '.imgp__media', ( media, from ) => media.currentTime - from, was );
	out.focus = await focused( page );
	await page.close();

	return { beside: out };
};

const bar = async () => {
	const out = {};
	const page = await open( 'audio' );
	const stuck = () => page.$$eval( '.imgp', ( all ) => all.map( ( one ) => one.classList.contains( 'is-stuck' ) ) );

	// Changed by something that is not one of its buttons.
	await page.$eval( '.imgp__media', ( media ) => { media.volume = 0.4; } );
	await sleep( 60 );
	out.slider = await page.$eval( '.imgp__volume-slider', ( slider ) => Number( slider.value ) );
	await page.$eval( '.imgp__media', ( media ) => { media.muted = true; } );
	await sleep( 60 );
	out.muted = await page.getAttribute( '.imgp__mute', 'aria-pressed' );
	await page.$eval( '.imgp__media', ( media ) => { media.muted = false; } );
	out.speedBefore = await page.getAttribute( '.imgp__speed', 'aria-label' );
	await page.click( '.imgp__speed' );
	out.speedAfter = await page.getAttribute( '.imgp__speed', 'aria-label' );
	out.speedShown = ( await page.textContent( '.imgp__speed' ) ).trim();

	await page.focus( '.imgp__more' );
	await page.keyboard.press( 'Enter' );
	await page.waitForSelector( '.imgp__more-menu:not([hidden])' );
	await page.evaluate( () => document.querySelector( '#before' ).focus() );
	await sleep( 60 );
	out.menuLeft = await page.$eval( '.imgp__more-menu', ( menu ) => menu.hidden );

	out.padBefore = await page.evaluate( () => getComputedStyle( document.body ).paddingBottom );
	await play( page );
	await page.evaluate( () => window.scrollTo( 0, 1400 ) );
	await page.waitForSelector( '.imgp.is-stuck', { timeout: 4000 } );
	out.floats = await stuck();
	out.room = await page.evaluate( () => [ parseFloat( document.documentElement.style.scrollPaddingBottom ), innerHeight - document.querySelector( '.imgp.is-stuck' ).getBoundingClientRect().top ] );
	// Going down the page by its links: none ends up under the bar.
	await page.evaluate( () => [ ...document.querySelectorAll( 'p a' ) ].find( ( link ) => link.getBoundingClientRect().top > innerHeight - 200 ).focus( { preventScroll: true } ) );

	let under = 0;

	for ( let i = 0; i < 12; i++ ) {
		await page.keyboard.press( 'Tab' );
		under += await page.evaluate( () => document.activeElement.getBoundingClientRect().bottom > document.querySelector( '.imgp.is-stuck' ).getBoundingClientRect().top + 1 ? 1 : 0 );
	}

	out.under = under;
	await page.click( '.is-stuck .imgp__play' );
	await sleep( 200 );
	out.pausedStays = ( await stuck() )[ 0 ] && await paused( page );
	await play( page, 1 );
	await sleep( 300 );
	out.oneFloats = await stuck();
	const from = await page.evaluate( () => scrollY );
	await page.focus( '.is-stuck .imgp__play' );
	await page.keyboard.press( 'Escape' );
	await sleep( 200 );
	out.closed = await stuck();
	out.closedAt = await focused( page );
	out.scrolled = Math.abs( await page.evaluate( () => scrollY ) - from );
	out.padAfter = await page.evaluate( () => getComputedStyle( document.body ).paddingBottom );
	await page.close();

	return { bar: out };
};

const chrome = async () => {
	const out = {};
	const page = await open( 'film' );
	const idle = () => page.$eval( '.imgp', ( one ) => one.classList.contains( 'is-chrome-idle' ) );

	await play( page );
	await sleep( 1500 );
	out.fades = await idle();
	await page.focus( '#after' );
	await page.keyboard.press( 'Shift+Tab' );
	out.inside = await page.evaluate( () => !! document.activeElement.closest( '.imgp__chrome' ) );
	await sleep( 1600 );
	out.staysForKeyboard = ! await idle();
	await page.close();

	return { chrome: out };
};

const kept = ( run ) => run().catch( ( error ) => ( { failed: String( error.stack ).slice( 0, 600 ) } ) );

return Object.assign( {}, ...await Promise.all( [ gate, beside, bar, chrome ].map( kept ) ) );
JS,
	array( 'emailMissing' => 'Falta', 'emailWrong' => 'Mal escrito', 'play' => 'Play', 'pause' => 'Pause' )
);

exec( 'rm -rf ' . escapeshellarg( $workdir ) );

$json = static fn( $value ): string => (string) json_encode( $value, JSON_UNESCAPED_UNICODE );

check( 'the pages ran, without an error', ! isset( $r['failed'] ) && array() === ( $r['errors'] ?? null ), $json( $r['failed'] ?? $r['errors'] ?? null ) );

echo PHP_EOL . '# A question over the picture' . PHP_EOL;
$g = (array) ( $r['gate'] ?? array() );
check( 'it stops the film and takes the keyboard to its field', true === ( $g['stopped'] ?? null ) && str_contains( (string) ( $g['focusIn'] ?? '' ), 'imgp__layer-input' ), $json( $g ) );
check( 'what it covers is out of reach of the Tab key', true === ( $g['inert'] ?? null ) && false === ( $g['reachedBehind'] ?? null ) );
check( 'sent empty, it says so', 'Falta' === ( $g['empty'] ?? null ), $json( $g['empty'] ?? null ) );
check( 'and the field is the one that says it', array( 'true', 'imgp__layer-error' ) === ( $g['tied'] ?? null ), $json( $g['tied'] ?? null ) );
check( 'which goes as it is put right', true === ( $g['mended'] ?? null ) );
check( 'something that is not an address is told apart from nothing', 'Mal escrito' === ( $g['wrong'] ?? null ), $json( $g['wrong'] ?? null ) );
check( 'a server that says no leaves the keyboard on the button, to try again', 'Ahora no' === ( $g['refused'] ?? null ) && str_contains( (string) ( $g['refusedAt'] ?? '' ), 'imgp__layer-button' ), $json( array( $g['refused'] ?? null, $g['refusedAt'] ?? null ) ) );
check( 'the thank-you is where the keyboard goes next', str_contains( (string) ( $g['thanksAt'] ?? '' ), 'imgp__layer-thanks' ), $json( $g['thanksAt'] ?? null ) );
check( 'and then back to the button that was pressed, with the film going on', str_contains( (string) ( $g['after'] ?? '' ), 'imgp__bigplay' ) && true === ( $g['goesOn'] ?? null ), $json( $g['after'] ?? null ) );
check( 'and everything within reach again', true === ( $g['released'] ?? null ) );
check( 'the big button says what it does now', 'Play' === ( $g['bigBefore'] ?? null ) && 'Pause' === ( $g['bigPlaying'] ?? null ), $json( array( $g['bigBefore'] ?? null, $g['bigPlaying'] ?? null ) ) );

echo PHP_EOL . '# The same beside a sound' . PHP_EOL;
$b = (array) ( $r['beside'] ?? array() );
check( 'the player is still there to use', true === ( $b['reachable'] ?? null ) );
check( 'but a gate that has to be answered is not walked round with its play button', true === ( $b['held'] ?? null ) && ( $b['moved'] ?? 9 ) < 0.4, $json( $b ) );
check( 'which leads to the question instead', str_contains( (string) ( $b['focus'] ?? '' ), 'imgp__layer-input' ), $json( $b['focus'] ?? null ) );

echo PHP_EOL . '# What the controls say' . PHP_EOL;
$s = (array) ( $r['bar'] ?? array() );
check( 'the volume follows whatever changed it', 0.4 === ( $s['slider'] ?? null ) && 'true' === ( $s['muted'] ?? null ), $json( array( $s['slider'] ?? null, $s['muted'] ?? null ) ) );
check( 'the speed button ends in the speed', str_ends_with( (string) ( $s['speedBefore'] ?? '' ), '1×' ) && '' !== ( $s['speedShown'] ?? '' ) && str_ends_with( (string) ( $s['speedAfter'] ?? '' ), $s['speedShown'] ) && $s['speedBefore'] !== $s['speedAfter'], $json( array( $s['speedBefore'] ?? null, $s['speedAfter'] ?? null ) ) );
check( 'the More menu closes when the keyboard leaves it', true === ( $s['menuLeft'] ?? null ) );

echo PHP_EOL . '# The bar that follows' . PHP_EOL;
check( 'it floats while it plays', array( true, false ) === ( $s['floats'] ?? null ), $json( $s['floats'] ?? null ) );
check( 'the page keeps clear of it', isset( $s['room'] ) && abs( $s['room'][0] - $s['room'][1] ) <= 1, $json( $s['room'] ?? null ) );
check( 'so no link the keyboard reaches is behind it', 0 === ( $s['under'] ?? null ), $json( $s['under'] ?? null ) );
check( 'paused from the bar, the bar stays to go on from', true === ( $s['pausedStays'] ?? null ) );
check( 'another player that starts takes its place', array( false, true ) === ( $s['oneFloats'] ?? null ), $json( $s['oneFloats'] ?? null ) );
check( 'Escape puts it away', array( false, false ) === ( $s['closed'] ?? null ), $json( $s['closed'] ?? null ) );
check( 'with the keyboard left on the player, and the page where it was', str_contains( (string) ( $s['closedAt'] ?? '' ), 'imgp__play' ) && ( $s['scrolled'] ?? 99 ) < 5, $json( array( $s['closedAt'] ?? null, $s['scrolled'] ?? null ) ) );
check( 'and the room it took given back', ( $s['padBefore'] ?? 1 ) === ( $s['padAfter'] ?? 2 ), $json( array( $s['padBefore'] ?? null, $s['padAfter'] ?? null ) ) );

echo PHP_EOL . '# The controls over a film' . PHP_EOL;
$c = (array) ( $r['chrome'] ?? array() );
check( 'they fade while nobody is using them', true === ( $c['fades'] ?? null ) );
check( 'but not from under the keyboard', true === ( $c['inside'] ?? null ) && true === ( $c['staysForKeyboard'] ?? null ), $json( $c ) );

echo PHP_EOL . ( $failures ? "{$failures} FAILURE(S)" : 'All checks passed.' ) . PHP_EOL;
exit( $failures ? 1 : 0 );
