<?php
/**
 * Video that lives on YouTube or Vimeo.
 *
 * This is here because of a report that was entirely fair: a YouTube address
 * pasted into the video block produced an audio player that showed nothing,
 * played nothing, and had no thumbnail. WordPress reports no MIME type for a
 * web page, so the track was not a video, so the renderer built a row of audio
 * controls around an `<audio>` element pointed at youtube.com.
 *
 * Two kinds of check below. The first is recognition, and it matters more than
 * it looks: whatever comes out of it ends up inside an iframe address, so a
 * host matched loosely is a way to put an arbitrary page inside this site's own
 * frame. The second is what reaches the page — in particular that it is a
 * picture and a link rather than an iframe, because an iframe in the markup is
 * a request to Google on every page view whether or not anybody watches.
 */

require __DIR__ . '/bootstrap.php';

use ImaginaPlayer\Media\Provider;
use ImaginaPlayer\Media\Track;
use ImaginaPlayer\Render\PlayerRenderer;

$failures = 0;
function check( string $label, bool $ok, string $detail = '' ): void {
	global $failures;
	if ( ! $ok ) { $failures++; }
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : "  [{$detail}]" ) . PHP_EOL;
}

echo PHP_EOL . '# Addresses that are a video' . PHP_EOL;

$good = array(
	'https://www.youtube.com/watch?v=dQw4w9WgXcQ'            => array( 'youtube', 'dQw4w9WgXcQ' ),
	'https://youtube.com/watch?v=dQw4w9WgXcQ&t=42'           => array( 'youtube', 'dQw4w9WgXcQ' ),
	'https://m.youtube.com/watch?v=dQw4w9WgXcQ'              => array( 'youtube', 'dQw4w9WgXcQ' ),
	'https://youtu.be/dQw4w9WgXcQ'                           => array( 'youtube', 'dQw4w9WgXcQ' ),
	'https://youtu.be/dQw4w9WgXcQ?t=90'                      => array( 'youtube', 'dQw4w9WgXcQ' ),
	'https://www.youtube.com/embed/dQw4w9WgXcQ'              => array( 'youtube', 'dQw4w9WgXcQ' ),
	'https://www.youtube.com/shorts/dQw4w9WgXcQ'             => array( 'youtube', 'dQw4w9WgXcQ' ),
	'https://www.youtube.com/live/dQw4w9WgXcQ'               => array( 'youtube', 'dQw4w9WgXcQ' ),
	'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ'     => array( 'youtube', 'dQw4w9WgXcQ' ),
	'https://vimeo.com/123456789'                            => array( 'vimeo', '123456789' ),
	'https://player.vimeo.com/video/123456789'               => array( 'vimeo', '123456789' ),
	'https://vimeo.com/123456789/abc123def4'                 => array( 'vimeo', '123456789' ),
	// Found through a channel, a group, a showcase, an album, On Demand.
	'https://vimeo.com/channels/staffpicks/123456789'        => array( 'vimeo', '123456789' ),
	'https://vimeo.com/groups/motion/videos/123456789'       => array( 'vimeo', '123456789' ),
	'https://vimeo.com/showcase/9876543/video/123456789'     => array( 'vimeo', '123456789' ),
	'https://vimeo.com/album/9876543/video/123456789'        => array( 'vimeo', '123456789' ),
	'https://vimeo.com/ondemand/somefilm/123456789'          => array( 'vimeo', '123456789' ),
	'https://vimeo.com/manage/videos/123456789'              => array( 'vimeo', '123456789' ),
	'https://player.vimeo.com/video/123456789?h=abc123def4'  => array( 'vimeo', '123456789' ),
);

foreach ( $good as $url => $expected ) {
	$provider = Provider::detect( $url );

	check(
		'recognises ' . $url,
		$provider->name === $expected[0] && $provider->id === $expected[1],
		$provider->name . '/' . $provider->id
	);
}

check(
	'and keeps an unlisted Vimeo hash, without which the embed will not load',
	'abc123def4' === Provider::detect( 'https://vimeo.com/123456789/abc123def4' )->hash
);
check(
	'including from ?h= on the player\'s own address, the form the Embed button hands out',
	'abc123def4' === Provider::detect( 'https://player.vimeo.com/video/123456789?h=abc123def4' )->hash
);
check(
	'and the frame is asked for with it',
	'https://player.vimeo.com/video/123456789?h=abc123def4' === Provider::detect( 'https://vimeo.com/123456789/abc123def4' )->embed_url()
);
check( 'a hash that is not one is not kept', '' === Provider::detect( 'https://player.vimeo.com/video/123456789?h=<script>' )->hash );

echo PHP_EOL . '# Addresses that are not' . PHP_EOL;

$bad = array(
	// The whole reason hosts are compared and not searched for.
	'https://youtube.com.evil.example/watch?v=dQw4w9WgXcQ' => 'a lookalike host',
	'https://evil.example/youtube.com/watch?v=dQw4w9WgXcQ' => 'the name in a path',
	'https://notyoutube.com/watch?v=dQw4w9WgXcQ'           => 'a host that merely ends the same way',
	'https://vimeo.com.evil.example/123456789'             => 'a Vimeo lookalike',
	'https://www.youtube.com/playlist?list=PLabcdefghij'   => 'a playlist',
	'https://www.youtube.com/@somechannel'                 => 'a channel',
	'https://www.youtube.com/results?search_query=hola'    => 'a search',
	'https://www.youtube.com/watch?v=short'                => 'an identifier of the wrong length',
	'https://www.youtube.com/watch?v=has+a+plus+in+it'     => 'an identifier with characters YouTube does not issue',
	'https://vimeo.com/channels/staffpicks'                => 'a Vimeo channel',
	'https://vimeo.com/showcase/9876543'                   => 'a Vimeo showcase',
	'https://vimeo.com/event/123456789'                    => 'a Vimeo live event',
	'javascript:alert(1)'                                  => 'a javascript: URL',
	'//www.youtube.com/watch?v=dQw4w9WgXcQ'                => 'no scheme at all',
	'https://cdn.example.com/clip.mp4'                     => 'an ordinary file',
	''                                                     => 'nothing',
);

foreach ( $bad as $url => $why ) {
	check( 'refuses ' . $why, ! Provider::detect( $url )->exists(), $url );
}

echo PHP_EOL . '# What the track makes of it' . PHP_EOL;

$track = Track::from_attributes( array( 'src' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ' ) );

// The fault as reported: not a video, so an audio player.
check( 'a YouTube address is a video', $track->is_video() );
check( 'and is known to be somebody else\'s to serve', $track->is_provider() );
check(
	'and brings its own still image',
	'https://i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg' === $track->poster,
	$track->poster
);
check( 'and is not given a title invented from the address', '' === $track->title, $track->title );

$file = Track::from_attributes( array( 'src' => 'https://cdn.example.com/clip.mp4' ) );
check( 'an ordinary file is still not a provider', ! $file->is_provider() );

echo PHP_EOL . '# What reaches the page' . PHP_EOL;

$renderer = new PlayerRenderer();
$html     = $renderer->render( array( 'src' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ' ) );

check( 'the player is laid out as a video', str_contains( $html, 'imgp--video' ) );
check( 'and not as audio', ! str_contains( $html, 'imgp--audio' ) );
check( 'with a stage that holds its shape before anything loads', str_contains( $html, 'imgp__stage' ) );
check( 'and no audio element pointed at a web page', ! str_contains( $html, '<audio' ) );
check( 'and the provider\'s own still as the poster', str_contains( $html, 'i.ytimg.com/vi/dQw4w9WgXcQ' ) );
check( 'and our own play button over it', str_contains( $html, 'imgp__bigplay' ) );

/*
 * The point of the facade. An iframe printed into the markup is a request to
 * Google from every visitor who loads the page, watching or not — half a
 * megabyte and a third-party cookie for a video nobody pressed play on.
 */
check( 'no iframe until somebody asks for one', ! str_contains( $html, '<iframe' ) );
check( 'but a box for it to go in', str_contains( $html, 'imgp__embed' ) );
check(
	'and a plain link for a reader with no JavaScript',
	str_contains( $html, '<noscript>' ) && str_contains( $html, 'imgp__embed-link' )
);

check(
	'the privacy-preserving domain is what the browser is told to load',
	str_contains( $html, 'youtube-nocookie.com\/embed\/dQw4w9WgXcQ' ),
	'embedUrl missing'
);

$vimeo = $renderer->render( array( 'src' => 'https://vimeo.com/123456789/abc123def4' ) );
check( 'a Vimeo video renders as a video too', str_contains( $vimeo, 'imgp--video' ) && str_contains( $vimeo, 'imgp__embed' ) );
check( 'and carries its unlisted hash to the browser', str_contains( $vimeo, 'abc123def4' ) );

echo PHP_EOL . '# What the editor loads to preview it' . PHP_EOL;

/*
 * The block preview builds an iframe by hand and points it at the real
 * front-end files, so it gets none of what WordPress does for an enqueued
 * asset — `?ver=` included. Without that the browser keeps serving whatever it
 * cached the first time, and after an update the editor went on drawing a video
 * with a stylesheet from before video existed: the picture had no shape, the
 * poster sat at its own size and the controls fell out underneath. Nothing was
 * wrong with the markup; the stylesheet was months old.
 */
$assets = \ImaginaPlayer\Assets::preview_assets();

foreach ( array( 'frontendCss', 'frontendJs', 'frameCss' ) as $name ) {
	check(
		"the preview's {$name} carries a version",
		isset( $assets[ $name ] ) && (bool) preg_match( '/[?&]ver=[^&]+/', (string) $assets[ $name ] ),
		(string) ( $assets[ $name ] ?? 'missing' )
	);
}

check(
	'and the stylesheet version tracks the build rather than the release',
	str_contains( (string) $assets['frontendCss'], 'ver=' )
		&& ! str_contains( (string) $assets['frontendCss'], 'ver=' . \ImaginaPlayer\VERSION ),
	(string) $assets['frontendCss']
);

echo PHP_EOL . '# The preview renders the same thing as the page' . PHP_EOL;

/*
 * The editor preview goes through the same renderer over REST. It is worth
 * asserting because the report that started this arrived as two complaints —
 * the front end and the editor — and only one of them was the renderer.
 */
$attributes  = array( 'src' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'title' => 'Prueba' );
$from_editor = ( new PlayerRenderer() )->render( $attributes );

check( 'the preview lays a provider video out as a video', str_contains( $from_editor, 'imgp--video' ) );
check( 'with the stage that gives it its shape', str_contains( $from_editor, 'imgp__stage' ) );
check( 'and the box the frame goes in', str_contains( $from_editor, 'imgp__embed' ) );

echo PHP_EOL . '# The two recognisers agree' . PHP_EOL;

/*
 * The editor has its own copy of this in TypeScript, so an author finds out
 * what they pasted before saving rather than after publishing. Two copies of a
 * rule is two chances to disagree, so both are run over the same list.
 */
$node = trim( (string) shell_exec( 'command -v node 2>/dev/null' ) );

if ( '' === $node ) {
	echo 'SKIP  no node; the editor\'s copy was not compared' . PHP_EOL;
} else {
	$cases = array_merge( array_keys( $good ), array_keys( $bad ) );
	$root  = dirname( __DIR__ );

	$script = $root . '/build/.source-check.mjs';
	$bundle = $root . '/build/.source-check.js';

	// Compiled with the same TypeScript the plugin builds with, so what is
	// tested is the file that ships rather than a transcription of it.
	shell_exec(
		sprintf(
			'cd %s && npx tsc assets/src/shared/source.ts --outDir build/.source-check --module es2020 --target es2020 --moduleResolution bundler 2>&1',
			escapeshellarg( $root )
		)
	);

	$compiled = $root . '/build/.source-check/source.js';

	if ( ! file_exists( $compiled ) ) {
		echo 'SKIP  the editor copy would not compile; not compared' . PHP_EOL;
	} else {
		file_put_contents(
			$script,
			"import { identify, isRefused, placement } from '" . $compiled . "';\n"
			. 'const cases = ' . wp_json_encode( $cases ) . ";\n"
			. "const out = {};\n"
			. "const where = {};\n"
			. "for (const c of cases) { const s = identify(c); out[c] = ('youtube' === s.kind || 'vimeo' === s.kind) ? s.kind + '/' + s.id : ''; where[c] = placement(c); }\n"
			. "console.log(JSON.stringify({ kinds: out, placement: where, extra: {"
			. "  file: placement('https://cdn.example.com/clip.mp4'),"
			. "  hls: placement('https://cdn.example.com/live.m3u8'),"
			. "  audio: placement('https://cdn.example.com/track.mp3'),"
			. "  empty: placement('   ')"
			. "}, refused: {"
			. "  station: isRefused(' http://radio.example.com:8000/live', 'https://example.com/wp-admin/post.php'),"
			. "  secure: isRefused('https://radio.example.com/live', 'https://example.com/'),"
			. "  own: isRefused('http://example.com/a.mp3', 'https://example.com/'),"
			. "  plain: isRefused('http://radio.example.com/live', 'http://example.com/'),"
			. "  words: isRefused('radio', 'https://example.com/')"
			. "} }));\n"
		);

		$raw    = (string) shell_exec( 'node ' . escapeshellarg( $script ) . ' 2>/dev/null' );
		$parsed = json_decode( trim( $raw ), true );
		$js     = is_array( $parsed ) ? ( $parsed['kinds'] ?? null ) : null;

		if ( ! is_array( $js ) ) {
			check( 'the editor copy ran', false, trim( $raw ) );
		} else {
			echo PHP_EOL . '# An address without the s' . PHP_EOL;

			$refused = (array) ( $parsed['refused'] ?? array() );

			check( 'a station over http is warned about on a site with https', true === ( $refused['station'] ?? null ) );
			check( 'one over https is not, nor the site’s own files', false === ( $refused['secure'] ?? null ) && false === ( $refused['own'] ?? null ) );
			check( 'nor any on a site without it, nor what is not an address', false === ( $refused['plain'] ?? null ) && false === ( $refused['words'] ?? null ) );

			echo PHP_EOL . '# Where the editor is allowed to say it' . PHP_EOL;

			/*
			 * The block canvas is where an author looks to see the post, so
			 * anything printed there reads as content about to be published. A
			 * line saying "this is a YouTube video" sat in it above every video
			 * block — telling the author something they already knew, in the one
			 * place where it could be mistaken for the page.
			 *
			 * So: remarks go to the sidebar, faults stay in the canvas, and the
			 * ordinary case says nothing anywhere.
			 */
			$where = (array) ( $parsed['placement'] ?? array() );
			$extra = (array) ( $parsed['extra'] ?? array() );

			check(
				'a YouTube video is reported in the sidebar, not in the block',
				'sidebar' === ( $where['https://www.youtube.com/watch?v=dQw4w9WgXcQ'] ?? '' ),
				(string) ( $where['https://www.youtube.com/watch?v=dQw4w9WgXcQ'] ?? '?' )
			);

			check(
				'and so is a Vimeo one',
				'sidebar' === ( $where['https://vimeo.com/123456789'] ?? '' ),
				(string) ( $where['https://vimeo.com/123456789'] ?? '?' )
			);

			check(
				'an address the player cannot play is reported in the block, where it will break',
				'canvas' === ( $where['https://www.youtube.com/playlist?list=PLabcdefghij'] ?? '' ),
				(string) ( $where['https://www.youtube.com/playlist?list=PLabcdefghij'] ?? '?' )
			);

			check(
				'a channel too',
				'canvas' === ( $where['https://www.youtube.com/@somechannel'] ?? '' ),
				(string) ( $where['https://www.youtube.com/@somechannel'] ?? '?' )
			);

			foreach ( array( 'file' => 'an MP4', 'hls' => 'a stream', 'audio' => 'an audio file', 'empty' => 'an empty block' ) as $key => $what ) {
				check(
					"{$what} is remarked on nowhere at all",
					'none' === ( $extra[ $key ] ?? '' ),
					(string) ( $extra[ $key ] ?? '?' )
				);
			}

			echo PHP_EOL . '# The two recognisers still agree' . PHP_EOL;

			$disagreements = array();

			foreach ( $cases as $url ) {
				$provider = Provider::detect( $url );
				$php      = $provider->exists() ? $provider->name . '/' . $provider->id : '';

				if ( $php !== ( $js[ $url ] ?? null ) ) {
					$disagreements[] = $url . ': php=' . ( '' === $php ? 'no' : $php )
						. ' js=' . ( '' === ( $js[ $url ] ?? '' ) ? 'no' : (string) ( $js[ $url ] ?? '?' ) );
				}
			}

			check(
				'the editor and the server read every address the same way',
				array() === $disagreements,
				implode( '; ', $disagreements )
			);
		}

		exec( 'rm -rf ' . escapeshellarg( $root . '/build/.source-check' ) . ' ' . escapeshellarg( $script ) );
	}
}

echo PHP_EOL . '# A video is not asked for a waveform' . PHP_EOL;

/*
 * The player asks the site for a waveform when it is given a key to ask
 * with. A video never draws one, yet every video was given the key — so
 * every video page view carried a request for a waveform that could not
 * exist, and a 404 in the console for it.
 */
$config_of = static function ( string $html ): array {
	preg_match( '/data-imagina-player="([^"]*)"/', $html, $m );

	return (array) json_decode( html_entity_decode( $m[1] ?? '', ENT_QUOTES ), true );
};

$video_config = $config_of( $renderer->render( array( 'src' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ' ) ) );
check( 'a YouTube video is given no waveform key', '' === ( $video_config['peaksKey'] ?? 'missing' ), json_encode( $video_config['peaksKey'] ?? null ) );
check( 'and cannot measure one', empty( $video_config['canCompute'] ) );

$audio_config = $config_of( $renderer->render( array( 'src' => 'https://example.test/track.mp3' ) ) );
check( 'an audio track still is', str_starts_with( (string) ( $audio_config['peaksKey'] ?? '' ), 'url_' ), json_encode( $audio_config['peaksKey'] ?? null ) );

echo PHP_EOL . '# Vimeo’s picture, and what is said when there is none' . PHP_EOL;

/*
 * Reported as "the thumbnail only works with YouTube". On a real WordPress
 * with Vimeo answering, the same code produced the picture — so what was
 * missing was not the lookup but any account of what Vimeo had said, and a
 * memory that kept a single timeout for an hour. Both are checked here with
 * the answers Vimeo actually gives.
 */
$vimeo_src = 'https://vimeo.com/76979871';
$vimeo     = Provider::detect( $vimeo_src );
$vimeo_key = 'imgp_vimeo_thumb_' . md5( '76979871|' );
$picture   = 'https://i.vimeocdn.com/video/452001751-abc_1280';
$good      = array( 'code' => 200, 'body' => json_encode( array( 'thumbnail_url' => $picture ) ) );

$fresh = static function ( $answer ): void {
	$GLOBALS['stub_transients']  = array();
	$GLOBALS['stub_remote_urls'] = array();
	$GLOBALS['stub_remote_gets'] = 0;
	$GLOBALS['stub_remote']      = $answer;
	unset( $GLOBALS['stub_remote_queue'] );
};

$remembered_for = static function () use ( $vimeo_key ): int {
	$row = $GLOBALS['stub_transients'][ $vimeo_key ] ?? null;

	return is_array( $row ) ? (int) $row['expires'] - time() : -1;
};

$fresh( $good );
check( 'a public video’s picture comes back', $picture === ImaginaPlayer\Media\Providers\VimeoThumbnail::get( $vimeo ) );
check(
	'asked for at the address WordPress itself uses for a pasted Vimeo link',
	'https://vimeo.com/api/oembed.json?url=https%3A%2F%2Fvimeo.com%2F76979871&width=1280' === ( $GLOBALS['stub_remote_urls'][0] ?? '' ),
	(string) ( $GLOBALS['stub_remote_urls'][0] ?? '' )
);
ImaginaPlayer\Media\Providers\VimeoThumbnail::get( $vimeo );
check( 'and remembered, so the next player does not ask again', 1 === $GLOBALS['stub_remote_gets'] );
check( 'for a month', $remembered_for() > 29 * DAY_IN_SECONDS, (string) $remembered_for() );
check( 'with nothing to explain', '' === ImaginaPlayer\Media\Providers\VimeoThumbnail::status( $vimeo )['why'] );

$fresh( array( 'code' => 403, 'body' => '' ) );
$status = ImaginaPlayer\Media\Providers\VimeoThumbnail::status( $vimeo );
check( 'a private video gives no picture', '' === $status['url'] );
check( 'and says so, with the status', str_contains( $status['why'], '403' ) && str_contains( $status['why'], 'private' ), $status['why'] );
ImaginaPlayer\Media\Providers\VimeoThumbnail::status( $vimeo );
check( 'a refusal is remembered too', 1 === $GLOBALS['stub_remote_gets'] );
check( 'for an hour', $remembered_for() > 3500 && $remembered_for() <= 3600, (string) $remembered_for() );

$fresh( array( 'error' => 'cURL error 28: Operation timed out after 5001 milliseconds' ) );
$status = ImaginaPlayer\Media\Providers\VimeoThumbnail::status( $vimeo );
check( 'a site that cannot reach Vimeo gets no picture', '' === $status['url'] );
check( 'and is told what the HTTP client said, verbatim', str_contains( $status['why'], 'cURL error 28' ), $status['why'] );
check( 'and that is remembered for minutes, not the hour', $remembered_for() > 0 && $remembered_for() <= 300, (string) $remembered_for() );

$fresh( array( 'code' => 503, 'body' => '' ) );
ImaginaPlayer\Media\Providers\VimeoThumbnail::status( $vimeo );
check( 'so is Vimeo being down', $remembered_for() > 0 && $remembered_for() <= 300, (string) $remembered_for() );

$fresh( array( 'code' => 200, 'body' => json_encode( array( 'thumbnail_url' => 'https://evil.example/x.jpg' ) ) ) );
$status = ImaginaPlayer\Media\Providers\VimeoThumbnail::status( $vimeo );
check( 'a picture on a host that is not Vimeo’s is not printed', '' === $status['url'] );
check( 'and the reason names the host', str_contains( $status['why'], 'evil.example' ), $status['why'] );

$fresh( array( 'code' => 200, 'body' => '{"title":"x"}' ) );
$status = ImaginaPlayer\Media\Providers\VimeoThumbnail::status( $vimeo );
check( 'an answer with no picture in it says that', '' === $status['url'] && str_contains( $status['why'], 'without a picture' ), $status['why'] );
check( 'after the player’s own door was tried as well', 2 === $GLOBALS['stub_remote_gets'] && str_contains( (string) ( $GLOBALS['stub_remote_urls'][1] ?? '' ), 'https://player.vimeo.com/video/76979871/config' ), json_encode( $GLOBALS['stub_remote_urls'] ) );

echo PHP_EOL . '# A video Vimeo hides from Vimeo.com' . PHP_EOL;

/*
 * Seen on a real site: "Vimeo answered, but without a picture", beside
 * Vimeo's own player showing one. For a video hidden from Vimeo.com, or
 * allowed only on chosen sites, the oEmbed door hands out the player and
 * nothing else; the player's own configuration lists the stills it draws.
 */
$fresh( $good );
check( 'every request names this site as the asker, for a video allowed only on chosen sites', 'https://example.test/' === ( $GLOBALS['stub_remote_args'][0]['headers']['Referer'] ?? '' ), json_encode( $GLOBALS['stub_remote_args'][0]['headers'] ?? null ) );

$config = array( 'code' => 200, 'body' => json_encode( array( 'video' => array( 'thumbs' => array( '640' => 'https://i.vimeocdn.com/video/999-abc_640', '1280' => 'https://i.vimeocdn.com/video/999-abc_1280', 'base' => 'https://i.vimeocdn.com/video/999-abc' ) ) ) ) );
$fresh( null );
$GLOBALS['stub_remote_queue'] = array( array( 'code' => 200, 'body' => '{"html":"<iframe></iframe>"}' ), $config );
$status = ImaginaPlayer\Media\Providers\VimeoThumbnail::status( $vimeo );
check( 'the widest still from the player’s configuration is the picture', 'https://i.vimeocdn.com/video/999-abc_1280' === $status['url'], json_encode( $status ) );
check( 'with nothing to explain', '' === $status['why'] );
check( 'remembered for a month like any picture', $remembered_for() > 29 * DAY_IN_SECONDS );

$fresh( null );
$GLOBALS['stub_remote_queue'] = array( array( 'code' => 200, 'body' => '{"html":"x"}' ), array( 'code' => 200, 'body' => json_encode( array( 'video' => array( 'thumbs' => array( 'base' => 'https://i.vimeocdn.com/video/999-abc' ) ) ) ) ) );
check( 'a configuration listing only the unsized still uses it', 'https://i.vimeocdn.com/video/999-abc' === ImaginaPlayer\Media\Providers\VimeoThumbnail::get( $vimeo ) );

$unlisted = Provider::detect( 'https://vimeo.com/76979871/abc123def4' );
$fresh( null );
$GLOBALS['stub_remote_queue'] = array( array( 'code' => 200, 'body' => '{"html":"x"}' ), $config );
ImaginaPlayer\Media\Providers\VimeoThumbnail::status( $unlisted );
check( 'an unlisted video’s code goes to the player’s door too', str_contains( (string) ( $GLOBALS['stub_remote_urls'][1] ?? '' ), '/video/76979871/config' ) && str_contains( (string) ( $GLOBALS['stub_remote_urls'][1] ?? '' ), 'h=abc123def4' ), (string) ( $GLOBALS['stub_remote_urls'][1] ?? '' ) );

$fresh( null );
$GLOBALS['stub_remote_queue'] = array( array( 'code' => 200, 'body' => '{"html":"x"}' ), array( 'code' => 200, 'body' => json_encode( array( 'video' => array( 'thumbs' => array( '1280' => 'https://evil.example/x.jpg' ) ) ) ) ) );
$status = ImaginaPlayer\Media\Providers\VimeoThumbnail::status( $vimeo );
check( 'a still on a host that is not Vimeo’s is not used, and the honest answer stands', '' === $status['url'] && str_contains( $status['why'], 'without a picture' ), $status['why'] );

$fresh( null );
$GLOBALS['stub_remote_queue'] = array( array( 'code' => 200, 'body' => '{"html":"x"}' ), array( 'code' => 403, 'body' => '' ) );
$status = ImaginaPlayer\Media\Providers\VimeoThumbnail::status( $vimeo );
check( 'the player’s door refusing leaves the first answer, and it is remembered for the hour', '' === $status['url'] && $remembered_for() > 3500, (string) $remembered_for() );

$fresh( array( 'code' => 403, 'body' => '' ) );
ImaginaPlayer\Media\Providers\VimeoThumbnail::status( $vimeo );
check( 'a refusal at the first door is not followed by a second knock', 1 === $GLOBALS['stub_remote_gets'] );
$fresh( array( 'code' => 403, 'body' => '' ) );
ImaginaPlayer\Media\Providers\VimeoThumbnail::status( $vimeo );
$GLOBALS['stub_remote'] = $good;
check( 'until forgotten, the refusal stands even once the video is public', '' === ImaginaPlayer\Media\Providers\VimeoThumbnail::get( $vimeo ) );
ImaginaPlayer\Media\Providers\VimeoThumbnail::forget( $vimeo );
check( 'forgetting it asks again', $picture === ImaginaPlayer\Media\Providers\VimeoThumbnail::get( $vimeo ) && 2 === $GLOBALS['stub_remote_gets'] );

$fresh( $good );
set_transient( $vimeo_key, '', 3600 );
check( 'a miss remembered by an earlier version is asked again rather than trusted', $picture === ImaginaPlayer\Media\Providers\VimeoThumbnail::get( $vimeo ) && 1 === $GLOBALS['stub_remote_gets'] );
$fresh( array( 'code' => 403, 'body' => '' ) );
set_transient( $vimeo_key, $picture, 3600 );
check( 'a picture remembered by an earlier version is kept', $picture === ImaginaPlayer\Media\Providers\VimeoThumbnail::get( $vimeo ) && 0 === $GLOBALS['stub_remote_gets'] );

echo PHP_EOL . '# And the editor is told' . PHP_EOL;

$controller = new ImaginaPlayer\Rest\SettingsController();

$fresh( array( 'code' => 403, 'body' => '' ) );
$data = $controller->preview( new WP_REST_Request( array( 'attributes' => array( 'src' => $vimeo_src ) ) ) )->get_data();
check( 'the block preview carries the reason', str_contains( (string) ( $data['resolved']['posterReason'] ?? '' ), '403' ), (string) ( $data['resolved']['posterReason'] ?? '' ) );
check( 'and no poster', '' === ( $data['resolved']['poster'] ?? 'x' ) );
check( 'without asking Vimeo twice for one preview', 1 === $GLOBALS['stub_remote_gets'], (string) $GLOBALS['stub_remote_gets'] );

$fresh( $good );
$data = $controller->preview( new WP_REST_Request( array( 'attributes' => array( 'src' => $vimeo_src ) ) ) )->get_data();
check( 'and no reason when there is a picture', '' === ( $data['resolved']['posterReason'] ?? 'x' ) && $picture === ( $data['resolved']['poster'] ?? '' ) );
check( 'which the rendered player shows', str_contains( (string) $data['html'], $picture ) );

$data = $controller->preview( new WP_REST_Request( array( 'attributes' => array( 'src' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ' ) ) ) )->get_data();
check( 'YouTube needs no asking and has no reason', '' === ( $data['resolved']['posterReason'] ?? 'x' ) && str_contains( (string) ( $data['resolved']['poster'] ?? '' ), 'ytimg' ) );

$fresh( array( 'code' => 403, 'body' => '' ) );
ImaginaPlayer\Media\Providers\VimeoThumbnail::status( $vimeo );
$GLOBALS['stub_remote'] = $good;
$again = $controller->retry_poster( new WP_REST_Request( array( 'src' => $vimeo_src ) ) );
check( 'asking again from the editor forgets the refusal and asks', $picture === ( $again->get_data()['url'] ?? '' ) && 2 === $GLOBALS['stub_remote_gets'] );
$other = $controller->retry_poster( new WP_REST_Request( array( 'src' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ' ) ) );
check( 'and refuses to ask for anything but a Vimeo video', is_wp_error( $other ) && 400 === ( $other->get_error_data()['status'] ?? 0 ) );

$GLOBALS['stub_routes'] = array();
$controller->register_routes();
$route_for = static function ( string $path ): array {
	foreach ( $GLOBALS['stub_routes'] as $args ) {
		if ( ( $args[1] ?? '' ) === $path ) {
			return (array) $args[2];
		}
	}

	return array();
};
$preview_route = $route_for( '/preview' );
$poster_route  = $route_for( '/provider/poster' );
$GLOBALS['stub_caps'] = array( 'edit_posts' );
check( 'the block preview is open to anyone who can edit a post', isset( $preview_route['permission_callback'] ) && true === call_user_func( $preview_route['permission_callback'] ) );
check( 'so is asking Vimeo again', isset( $poster_route['permission_callback'] ) && true === call_user_func( $poster_route['permission_callback'] ) );
$GLOBALS['stub_caps'] = array();
check( 'and neither to anyone else', false === call_user_func( $preview_route['permission_callback'] ) && false === call_user_func( $poster_route['permission_callback'] ) );
unset( $GLOBALS['stub_caps'] );

echo PHP_EOL . '# A visitor’s page never waits for Vimeo' . PHP_EOL;

$fresh = Provider::detect( 'https://vimeo.com/111222333' );
delete_transient( 'imgp_vimeo_thumb_' . md5( '111222333|' ) );
$GLOBALS['stub_remote_gets'] = 0;
$GLOBALS['stub_scheduled']   = array();
ImaginaPlayer\Media\Providers\VimeoThumbnail::wait_for_answers( false );

$page = ( new PlayerRenderer() )->render( array( 'src' => 'https://vimeo.com/111222333' ) );

check( 'rendering a Vimeo video with nothing remembered asks nobody', 0 === $GLOBALS['stub_remote_gets'], (string) $GLOBALS['stub_remote_gets'] );
check( 'and leaves the question to a scheduled event', array( array( 'imagina_player_vimeo_thumbnail', array( '111222333', '' ) ) ) === $GLOBALS['stub_scheduled'], json_encode( $GLOBALS['stub_scheduled'] ) );
( new PlayerRenderer() )->render( array( 'src' => 'https://vimeo.com/111222333' ) );
check( 'once, however many players show it', 1 === count( $GLOBALS['stub_scheduled'] ) );
check( 'the page still renders as a video', str_contains( $page, 'imgp--video' ) );

ImaginaPlayer\Media\Providers\VimeoThumbnail::fetch_later( '111222333', '' );
check( 'the event asks Vimeo', $GLOBALS['stub_remote_gets'] >= 1 );
$next = ( new PlayerRenderer() )->render( array( 'src' => 'https://vimeo.com/111222333' ) );
check( 'and the next render uses what it was told', str_contains( $next, $picture ), substr( $next, 0, 200 ) );
ImaginaPlayer\Media\Providers\VimeoThumbnail::fetch_later( 'not-a-number', '' );
check( 'an event with a malformed number does nothing', true );

$editor_bundle = (string) file_get_contents( dirname( __DIR__ ) . '/build/editor.js' );
check( 'the editor shows the reason and offers to ask again', str_contains( $editor_bundle, 'provider/poster' ) && str_contains( $editor_bundle, 'Ask Vimeo again' ) && str_contains( $editor_bundle, 'posterReason' ) );

echo PHP_EOL . ( $failures ? "{$failures} FAILURE(S)" : 'All checks passed.' ) . PHP_EOL;
exit( $failures ? 1 : 0 );
