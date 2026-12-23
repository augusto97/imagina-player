<?php
/**
 * Versions offered to the site: only ours, and only from where they are
 * published.
 */

require __DIR__ . '/bootstrap.php';

use ImaginaPlayer\Support\Updates;

$failures = 0;
function check( string $label, bool $ok, string $detail = '' ): void {
	global $failures;
	if ( ! $ok ) { $failures++; }
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : "  [{$detail}]" ) . PHP_EOL;
}

$GLOBALS['site_transients'] = array();
function get_site_transient( $key ) { return $GLOBALS['site_transients'][ $key ][0] ?? false; }
function set_site_transient( $key, $value, $ttl = 0 ) { $GLOBALS['site_transients'][ $key ] = array( $value, $ttl ); return true; }

$commit = str_repeat( 'ab12', 10 );
$told   = array(
	'version'      => '9.0.1',
	'package'      => "https://raw.githubusercontent.com/augusto97/imagina-player/{$commit}/imagina-player-9.0.1.zip",
	'requires'     => '6.5',
	'requires_php' => '8.0',
	'tested'       => '7.2',
	'date'         => '2026-12-23',
	'changelog'    => '<h4>9.0.1</h4><p>Algo.</p><script>malo()</script>',
);

$ours   = plugin_basename( ImaginaPlayer\FILE );
$header = array( 'UpdateURI' => 'https://github.com/augusto97/imagina-player' );

/** What the site would be offered, given an answer. */
function offered( $answer, string $file, array $header ) {
	$GLOBALS['site_transients']  = array();
	$GLOBALS['stub_remote_args'] = array();
	$GLOBALS['stub_remote']      = is_array( $answer ) && isset( $answer['error'] )
		? $answer
		: array( 'code' => 200, 'body' => is_string( $answer ) ? $answer : json_encode( $answer ) );

	return ( new Updates() )->offer( false, $header, $file );
}

echo '# What is offered' . PHP_EOL;

$offer = offered( $told, $ours, $header );

check( 'a newer version is offered, with its file', is_array( $offer ) && '9.0.1' === $offer['version'] && $told['package'] === $offer['package'], (string) json_encode( $offer ) );
check( 'and with what it needs', '8.0' === $offer['requires_php'] && '7.2' === $offer['tested'] );
check( 'WordPress is told whose it is', $header['UpdateURI'] === $offer['id'] && 'imagina-player' === $offer['slug'] );
check( 'the request does not say which site is asking', 'Imagina Player' === ( $GLOBALS['stub_remote_args'][0]['user-agent'] ?? '' ) );

$before = $GLOBALS['stub_remote_gets'];
( new Updates() )->offer( false, $header, $ours );
check( 'it is not asked again right away', $before === $GLOBALS['stub_remote_gets'] );

check( 'another plugin with its code on the same site is left alone', false === offered( $told, 'otro/otro.php', $header ) );

echo PHP_EOL . '# What is not' . PHP_EOL;

foreach (
	array(
		'a file from anywhere else'               => array( 'package' => 'https://example.test/imagina-player-9.0.1.zip' ),
		'one from another repository'             => array( 'package' => "https://raw.githubusercontent.com/otro/imagina-player/{$commit}/imagina-player-9.0.1.zip" ),
		'one that climbs out of this one'         => array( 'package' => "https://raw.githubusercontent.com/augusto97/imagina-player/../otro/{$commit}/imagina-player-9.0.1.zip" ),
		'one that is not the version it says'     => array( 'package' => "https://raw.githubusercontent.com/augusto97/imagina-player/{$commit}/imagina-player-1.0.0.zip" ),
		'one over plain http'                     => array( 'package' => "http://raw.githubusercontent.com/augusto97/imagina-player/{$commit}/imagina-player-9.0.1.zip" ),
		'a version that is not one'               => array( 'version' => '9.0.1-<b>' ),
		'an answer with other things in it'       => array( 'version' => array( 1 ), 'package' => array( 2 ) ),
	) as $label => $changes
) {
	check( $label, false === offered( array_merge( $told, $changes ), $ours, $header ) );
}

check( 'nothing at all, when the answer is not one', false === offered( '<html>404</html>', $ours, $header ) );
check( 'nor when there is no answer', false === offered( array( 'error' => 'timeout' ), $ours, $header ) );
check( 'which is asked again sooner than a good one', 600 === $GLOBALS['site_transients']['imgp_update'][1], (string) $GLOBALS['site_transients']['imgp_update'][1] );

add_filter( 'imagina_player_update_url', static fn() => '' );
$before = $GLOBALS['stub_remote_gets'];
check( 'a site can ask for nothing to be asked', false === offered( $told, $ours, $header ) && $before === $GLOBALS['stub_remote_gets'] );
remove_all_filters( 'imagina_player_update_url' );

echo PHP_EOL . '# "View details"' . PHP_EOL;

offered( $told, $ours, $header );
$details = ( new Updates() )->details( false, 'plugin_information', (object) array( 'slug' => 'imagina-player' ) );
check( 'says what changed', is_object( $details ) && str_contains( $details->sections['changelog'], '9.0.1' ) );
check( 'with nothing in it that runs', ! str_contains( $details->sections['changelog'], '<script' ) );
check( 'and answers for nobody else', false === ( new Updates() )->details( false, 'plugin_information', (object) array( 'slug' => 'akismet' ) ) );

echo PHP_EOL . '# The file a release publishes' . PHP_EOL;

$root = dirname( __DIR__ );
$made = json_decode( (string) shell_exec( 'php ' . escapeshellarg( $root . '/bin/make-update.php' ) . ' ' . $commit ), true );

check( 'is one the plugin takes', is_array( offered( $made, $ours, $header ) ), (string) json_encode( $made['package'] ?? null ) );
check( 'says the version the plugin is', ImaginaPlayer\VERSION === ( $made['version'] ?? '' ) );
check( 'and what changed in it', str_contains( (string) ( $made['changelog'] ?? '' ), '<h4>' . ImaginaPlayer\VERSION . '</h4>' ) );
check( 'the plugin says where it comes from', 1 === preg_match( '#^ \* Update URI:\s+https://github\.com/#m', (string) file_get_contents( $root . '/imagina-player.php' ) ) );

echo PHP_EOL . ( $failures ? "{$failures} FAILURE(S)" : 'All update checks passed.' ) . PHP_EOL;
exit( $failures ? 1 : 0 );
