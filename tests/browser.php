<?php
/**
 * A site for a browser to visit.
 *
 * `https://example.test` answered out of folders: the built plugin at the
 * address the plugin says it is at, a folder of media, and a page. Nothing
 * leaves the machine, and a page has an origin, a referrer and ranges to seek
 * in, which a file opened from the disk does not.
 */

function imgp_test_browser(): string {
	$candidates = array_merge(
		array( (string) getenv( 'CHROMIUM_BIN' ) ),
		glob( '/opt/pw-browsers/chromium_headless_shell-*/chrome*linux*/{headless_shell,chrome-headless-shell}', GLOB_BRACE ) ?: array(),
		glob( '/opt/pw-browsers/chromium-*/chrome-linux*/chrome' ) ?: array()
	);

	foreach ( $candidates as $candidate ) {
		if ( '' !== $candidate && is_executable( $candidate ) ) {
			return $candidate;
		}
	}

	return '';
}

/**
 * A minute of a low hum, for a player to really play. Under a name that ends
 * in .mp4 it is a film with nothing to see, which a browser plays the same.
 */
function imgp_test_wav( int $seconds = 60 ): string {
	$rate = 8000;
	$wave = '';

	for ( $i = 0; $i < $rate; $i++ ) {
		$wave .= chr( 128 + (int) round( 8 * sin( 2 * M_PI * 110 * $i / $rate ) ) );
	}

	$data = str_repeat( $wave, $seconds );

	return 'RIFF' . pack( 'V', 36 + strlen( $data ) ) . 'WAVEfmt ' . pack( 'VvvVVvv', 16, 1, 1, $rate, $rate, 1, 8 ) . 'data' . pack( 'V', strlen( $data ) ) . $data;
}

/**
 * Open pages and run a script on them.
 *
 * @param string                $workdir Folder for what is written, emptied by the caller.
 * @param array<string, string> $pages   Bodies by path: `''` is the front page.
 * @param string                $script  An async function's body, given `open( path, options )` and `sleep( ms )`; what it returns comes back.
 * @return array<string, mixed>
 */
function imgp_test_visit( string $workdir, array $pages, string $script, array $i18n = array() ): array {
	$root = dirname( __DIR__ );

	foreach ( $pages as $path => $body ) {
		$config = json_encode( array( 'restUrl' => 'https://example.test/wp-json/imagina-player/v1', 'lazyInit' => false, 'maxComputeBytes' => 0, 'assetUrl' => 'https://example.test/build/', 'i18n' => (object) $i18n ) );

		file_put_contents(
			"{$workdir}/page-{$path}.html",
			'<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Test</title><link rel="stylesheet" href="/build/style-frontend.css">'
			. '<style>body{margin:0}main{max-width:640px;margin:0 auto;padding:20px}</style></head><body>' . $body
			. "<script>window.imaginaPlayer = {$config};</script><script src=\"/build/frontend.js\"></script></body></html>"
		);
	}

	file_put_contents(
		$workdir . '/run.js',
		<<<JS
const { chromium } = require( 'playwright' );
const fs = require( 'fs' );
const path = require( 'path' );
const [ , , build, work ] = process.argv;
const types = { '.js': 'text/javascript', '.css': 'text/css', '.html': 'text/html', '.vtt': 'text/vtt', '.wav': 'audio/wav', '.mp4': 'audio/wav' };
const sleep = ( ms ) => new Promise( ( done ) => setTimeout( done, ms ) );

( async () => {
	const browser = await chromium.launch( { executablePath: process.env.CHROMIUM_BIN, args: [ '--autoplay-policy=no-user-gesture-required', '--mute-audio' ] } );
	const errors = [];

	const open = async ( name = '', options = {} ) => {
		const page = await browser.newPage( { viewport: { width: 900, height: 700 }, ...options } );

		page.asked = [];
		page.setDefaultTimeout( 8000 );
		page.on( 'pageerror', ( error ) => errors.push( String( error ) ) );
		await page.route( '**/*', ( route ) => {
			const url = new URL( route.request().url() );
			let file = path.join( work, 'page-' + url.pathname.slice( 1 ) + '.html' );

			page.asked.push( url.pathname );

			if ( url.pathname.startsWith( '/build/' ) ) {
				file = path.join( build, path.basename( url.pathname ) );
			} else if ( url.pathname.startsWith( '/wp-content/uploads/' ) ) {
				file = path.join( work, 'uploads', url.pathname.slice( 20 ) );
			}

			if ( 'example.test' !== url.hostname || ! fs.existsSync( file ) ) {
				return options.answer ? options.answer( route, url ) : route.fulfill( { status: 404, body: '' } );
			}

			const body = fs.readFileSync( file );
			const range = /^bytes=(\\d+)-(\\d*)/.exec( route.request().headers().range || '' );
			const type = types[ path.extname( file ) ] || 'text/html';

			if ( ! range ) {
				return route.fulfill( { body, contentType: type, headers: { 'accept-ranges': 'bytes' } } );
			}

			const from = Number( range[ 1 ] );
			const to = Math.min( body.length - 1, range[ 2 ] ? Number( range[ 2 ] ) : body.length - 1 );

			return route.fulfill( { status: 206, body: body.subarray( from, to + 1 ), contentType: type, headers: { 'accept-ranges': 'bytes', 'content-range': `bytes \${ from }-\${ to }/\${ body.length }` } } );
		} );
		await page.goto( 'https://example.test/' + name );
		await page.waitForSelector( '.imgp.is-enhanced', { timeout: 10000 } );

		return page;
	};

	const run = async () => {
{$script}
	};

	const out = await run();

	console.log( 'RESULT:' + JSON.stringify( { ...out, errors } ) );
	await browser.close();
} )().catch( ( error ) => {
	console.log( 'RESULT:' + JSON.stringify( { failed: String( error.stack ).slice( 0, 900 ) } ) );
	process.exit( 0 );
} );
JS
	);

	$said = (string) shell_exec(
		sprintf(
			'CHROMIUM_BIN=%s NODE_PATH=%s timeout 90 node %s %s %s 2>&1',
			escapeshellarg( imgp_test_browser() ),
			escapeshellarg( $root . '/node_modules' ),
			escapeshellarg( $workdir . '/run.js' ),
			escapeshellarg( $root . '/build' ),
			escapeshellarg( $workdir )
		)
	);

	return preg_match( '/^RESULT:(.*)$/m', $said, $found )
		? (array) json_decode( $found[1], true )
		: array( 'failed' => substr( $said, 0, 900 ) );
}
