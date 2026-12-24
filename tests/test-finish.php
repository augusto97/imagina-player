<?php
/**
 * How what was added since 1.58 looks, measured in a browser.
 *
 * A message that squeezed the player it was about into a third column; a
 * volume that looked the same at a tenth as at full; the cards of a grid a
 * few pixels in from the player above them, with their time far from the
 * picture it belongs to; corners of nought that nobody had chosen, on
 * everything that has corners of its own; and a warning about a station's
 * missing waveform.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/browser.php';

use ImaginaPlayer\Player\Attributes;
use ImaginaPlayer\Player\Config;
use ImaginaPlayer\Render\PlayerRenderer;
use ImaginaPlayer\Render\PlaylistRenderer;

$failures = 0;
function check( string $label, bool $ok, string $detail = '' ): void {
	global $failures;
	if ( ! $ok ) { $failures++; }
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : "  [{$detail}]" ) . PHP_EOL;
}

$root    = dirname( __DIR__ );
$workdir = $root . '/build/.finish-test';
$uploads = $workdir . '/uploads';

wp_mkdir_p( $uploads );

$GLOBALS['stub_uploads_dir'] = $uploads;

file_put_contents( $uploads . '/uno.wav', imgp_test_wav( 30 ) );

$at    = 'https://example.test/wp-content/uploads/';
$audio = array( 'src' => $at . 'uno.wav', 'title' => 'Uno', 'artist' => 'Ana' );

echo '# Corners' . PHP_EOL;

$vars = static fn( array $given ): array => Config::css_variables( Config::resolve( Attributes::sanitize( $audio + $given ) ) );

check( 'with none chosen, each part keeps its own', ! isset( $vars( array() )['--imgp-radius'] ), (string) json_encode( $vars( array() )['--imgp-radius'] ?? null ) );
check( 'some, and they are those', '12px' === ( $vars( array( 'borderRadius' => 12 ) )['--imgp-radius'] ?? '' ) );
check( 'and nought, chosen, is square', '0px' === ( $vars( array( 'borderRadius' => 0 ) )['--imgp-radius'] ?? '' ) );

echo PHP_EOL . '# A list' . PHP_EOL;

$items = array(
	array( 'id' => 1, 'thumbnail' => $at . 'a.jpg' ) + $audio,
	array( 'title' => 'Dos' ) + $audio,
	array( 'title' => 'Tres' ) + $audio,
);
$list  = static fn( string $layout ): string => ( new PlaylistRenderer() )->render( array( 'items' => $items, 'layout' => $layout ) );

/** Whether a card's time is printed on its cover, or after its title. */
$timed = static fn( string $html ): bool => 1 === preg_match( '/imgp-playlist__cover[^>]*>(?:(?!<\/span><span class="imgp-playlist__text).)*imgp-playlist__time/s', $html );

foreach ( array( 'grid' => true, 'rail' => true, 'slider' => true, 'list' => false ) as $layout => $on ) {
	$html = $list( $layout );
	check( "{$layout}: the time goes " . ( $on ? 'on the cover' : 'at the end of its row' ), ! str_contains( $html, 'imgp-playlist__time' ) || $on === $timed( $html ) );
}

echo PHP_EOL . '# In the editor' . PHP_EOL;

$edit  = (string) file_get_contents( $root . '/assets/src/editor/edit.tsx' );
$lists = (string) file_get_contents( $root . '/assets/src/editor/playlist.tsx' );

check( 'a station is not told that it has no waveform', 1 === preg_match( '/<WaveformNotice.*?disabled=\{[^}]*attributes\.station/s', $edit ) && str_contains( $lists, '! automatic && ! attributes.stations && (' ) );

echo PHP_EOL . '# In a browser' . PHP_EOL;

if ( '' === imgp_test_browser() ) {
	echo 'SKIP  no Chromium found; nothing was measured' . PHP_EOL;
	exec( 'rm -rf ' . escapeshellarg( $workdir ) );
	echo PHP_EOL . ( $failures ? "{$failures} FAILURE(S)" : 'All checks passed.' ) . PHP_EOL;
	exit( $failures ? 1 : 0 );
}

$one    = static fn( array $given ): string => ( new PlayerRenderer() )->render( $given + $audio );
$broken = '';

foreach ( array( 'wave', 'card', 'compact', 'pill', 'minimal' ) as $skin ) {
	$broken .= '<div id="' . $skin . '">' . $one( array( 'src' => $at . 'no-esta.mp3', 'skin' => $skin, 'thumbnail' => $at . 'a.jpg' ) ) . '</div>';
}

$r = imgp_test_visit(
	$workdir,
	array(
		'volume' => '<main>' . $one( array( 'showVolume' => 'yes' ) ) . '</main>',
		'broken' => "<main>{$broken}</main>",
		'grid'   => '<main>' . $list( 'grid' ) . '</main>',
		'list'   => '<main>' . $list( 'list' ) . '</main>',
	),
	<<<'JS'
const out = {};

const volume = async () => {
	const page = await open( 'volume' );
	const fill = () => page.$eval( '.imgp__volume input', ( slider ) => slider.style.getPropertyValue( '--imgp-volume' ) );

	await page.waitForFunction( () => '100%' === document.querySelector( '.imgp__volume input' ).style.getPropertyValue( '--imgp-volume' ) );
	await page.$eval( '.imgp__media', ( media ) => { media.volume = 0.25; } );
	await sleep( 100 );
	out.quarter = await fill();
	await page.$eval( '.imgp__media', ( media ) => { media.muted = true; } );
	await sleep( 100 );
	out.muted = await fill();
};

const broken = async ( width ) => {
	const page = await open( 'broken', { viewport: { width, height: 900 } } );

	await page.waitForSelector( '#card .imgp' );
	await page.$$eval( '.imgp__play', ( all ) => all.forEach( ( one ) => one.click() ) );
	await page.waitForFunction( () => 5 === document.querySelectorAll( '.imgp__trouble' ).length );

	return page.$$eval( '.imgp', ( all ) => Object.fromEntries( all.map( ( player ) => {
		const box = player.querySelector( '.imgp__trouble' ).getBoundingClientRect();
		const bar = player.querySelector( '.imgp__play' ).getBoundingClientRect();

		return [ player.parentElement.id, { share: box.width / player.clientWidth, apart: box.top >= bar.bottom - 1 || box.bottom <= bar.top + 1, inside: player.scrollWidth <= player.clientWidth + 1 } ];
	} ) ) );
};

const grid = async () => {
	const page = await open( 'grid' );

	await page.waitForSelector( '.imgp-playlist__cover' );
	out.grid = await page.evaluate( () => {
		const covers = [ ...document.querySelectorAll( '.imgp-playlist__cover' ) ].map( ( one ) => one.getBoundingClientRect() );
		const items = document.querySelector( '.imgp-playlist__items' ).getBoundingClientRect();

		return [ Math.round( covers[ 0 ].left - items.left ), Math.round( items.right - covers[ 2 ].right ) ];
	} );
};

const list = async () => {
	const page = await open( 'list' );
	const bars = () => page.$eval( '.imgp-playlist__item.is-current .imgp-playlist__link', ( link ) => link.getAnimations( { subtree: true } ).filter( ( one ) => 'running' === one.playState && 'imgp-bars' === one.animationName ).length );

	await page.waitForSelector( '.imgp-playlist__item.is-current' );
	out.still = await bars();
	await page.$eval( '.imgp__media', ( media ) => media.play() );
	await sleep( 300 );
	out.moving = await bars();
};

// The other stylesheet, as WordPress serves it to a page in Arabic.
const mirrored = async () => {
	const page = await open( 'list' );

	await page.waitForSelector( '.imgp__time--total' );
	await page.evaluate( () => new Promise( ( done ) => {
		const link = document.querySelector( 'link' );

		document.documentElement.dir = 'rtl';
		link.onload = done;
		link.href = '/build/style-frontend-rtl.css';
	} ) );
	await page.$eval( '.imgp__media', ( media ) => { media.currentTime = 6; } );
	await sleep( 300 );
	out.mirrored = await page.evaluate( () => {
		const at = ( name ) => document.querySelector( name ).getBoundingClientRect();
		const bar = at( '.imgp__scrubber' );
		const now = at( '.imgp__time--current' );

		return { now: now.width, from: ( now.left - bar.left ) / bar.width, end: Math.round( bar.right - at( '.imgp__time--total' ).right ), art: at( '.imgp-playlist__cover' ).left > at( '.imgp-playlist__title' ).left };
	} );
};

[ , out.wide, out.phone ] = await Promise.all( [ volume(), broken( 900 ), broken( 390 ), grid(), list(), mirrored() ] );

return out;
JS
);

exec( 'rm -rf ' . escapeshellarg( $workdir ) );

$json = static fn( $value ): string => (string) json_encode( $value, JSON_UNESCAPED_UNICODE );

check( 'the pages ran, without an error', ! isset( $r['failed'] ) && array() === ( $r['errors'] ?? null ), $json( $r['failed'] ?? $r['errors'] ?? null ) );
check( 'the volume is drawn up to where it is', '25%' === ( $r['quarter'] ?? '' ), $json( $r['quarter'] ?? null ) );
check( 'and empty when muted', '0%' === ( $r['muted'] ?? '' ), $json( $r['muted'] ?? null ) );

foreach ( array( 'wide', 'phone' ) as $size ) {
	foreach ( (array) ( $r[ $size ] ?? array( 'none' => array() ) ) as $skin => $seen ) {
		check( "{$size}, {$skin}: what went wrong is said across the player, clear of its button", ( $seen['share'] ?? 0 ) > 0.8 && true === ( $seen['apart'] ?? null ) && true === ( $seen['inside'] ?? null ), $json( $seen ) );
	}
}

check( 'a grid starts and ends where the player above it does', array( 0, 0 ) === ( $r['grid'] ?? null ), $json( $r['grid'] ?? null ) );
$other = $r['mirrored'] ?? array();
check( 'right to left, the page turns round', true === ( $other['art'] ?? null ), $json( $other ) );
check( 'and time does not: what has played is counted from the left, on a badge its own size', ( $other['now'] ?? 999 ) < 60 && abs( ( $other['from'] ?? 0 ) - 0.2 ) < 0.1 && 0 === ( $other['end'] ?? null ), $json( $other ) );
check( 'the bars of the current track are still until it plays', 0 === ( $r['still'] ?? null ) && ( $r['moving'] ?? 0 ) > 0, $json( array( $r['still'] ?? null, $r['moving'] ?? null ) ) );

echo PHP_EOL . ( $failures ? "{$failures} FAILURE(S)" : 'All checks passed.' ) . PHP_EOL;
exit( $failures ? 1 : 0 );
