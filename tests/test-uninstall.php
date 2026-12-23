<?php
/**
 * Uninstall leaves nothing behind — including the vault directory.
 *
 * Found on a real site: every protected file had been moved back, and the
 * vault stayed, empty but for its deny rules. This runs the real uninstall
 * script against a real directory tree, then asks the same code what it does
 * with a tree that still holds a file — which is the case that must not be
 * "tidied": the rules that keep that file from being served stay beside it.
 */

require __DIR__ . '/bootstrap.php';

use ImaginaPlayer\Protection\Vault;

$failures = 0;
function check( string $label, bool $ok, string $detail = '' ): void {
	global $failures;
	if ( ! $ok ) { $failures++; }
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : "  [{$detail}]" ) . PHP_EOL;
}

function make_vault( string $dir, bool $with_stray ): void {
	mkdir( $dir . '/2026/09', 0777, true );
	mkdir( $dir . '/empty', 0777, true );
	file_put_contents( $dir . '/index.php', '<?php // Silence.' );
	file_put_contents( $dir . '/.htaccess', 'Deny from all' );
	file_put_contents( $dir . '/web.config', '<configuration />' );

	if ( $with_stray ) {
		file_put_contents( $dir . '/2026/09/left-behind.mp3', 'not ours to delete' );
	}
}

function tree( string $dir ): array {
	if ( ! is_dir( $dir ) ) {
		return array();
	}

	$out = array();
	$it  = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST );

	foreach ( $it as $path => $info ) {
		$out[] = substr( $path, strlen( $dir ) + 1 );
	}

	sort( $out );

	return $out;
}

$uploads = sys_get_temp_dir() . '/imgp-uninstall-' . getmypid();
$GLOBALS['stub_uploads_dir'] = $uploads;
mkdir( $uploads, 0777, true );

echo '# The real script, against a vault with nothing left in it' . PHP_EOL;

$vault = Vault::base_dir();
make_vault( $vault, false );
mkdir( $uploads . '/imagina-player' );
touch( $uploads . '/imagina-player/station-0123456789abcdef.json' );
touch( $uploads . '/imagina-player/something-else.txt' );
mkdir( $uploads . '/imagina-player/samples' );
touch( $uploads . '/imagina-player/samples/12-0123456789abcdef0123.mp3' );
mkdir( $uploads . '/imagina-player/covers' );
touch( $uploads . '/imagina-player/covers/' . md5( 'https://img.example.com/show.jpg' ) . '.jpg' );
$GLOBALS['stub_options']['imagina_player_list_pages'] = array( '12 posts:post' );

check( 'the vault is there before', is_dir( $vault ) && is_file( $vault . '/.htaccess' ) );

define( 'WP_UNINSTALL_PLUGIN', true );
require dirname( __DIR__ ) . '/uninstall.php';

check( 'and gone after', ! is_dir( $vault ), implode( ' ', tree( $vault ) ) );
check( 'the uploads folder itself is untouched', is_dir( $uploads ) );
check( 'what the stations were playing, the covers of the feeds and the pieces of closed files are gone, and nothing else beside it', array( 'something-else.txt' ) === tree( $uploads . '/imagina-player' ), implode( ' ', tree( $uploads . '/imagina-player' ) ) );
check( 'and the note of which pages have a list that fills itself', false === get_option( 'imagina_player_list_pages', false ) );
unlink( $uploads . '/imagina-player/something-else.txt' );
rmdir( $uploads . '/imagina-player' );
// By name and whatever they carry: these two are scheduled with a file or a
// lead in them, which is what clearing them without arguments never found.
$unscheduled = (array) ( $GLOBALS['stub_unscheduled'] ?? array() );
check( 'every scheduled event was taken off, by name', in_array( 'imagina_player_generate_peaks', $unscheduled, true ) && in_array( 'imagina_player_deliver_leads', $unscheduled, true ), implode( ' ', $unscheduled ) );

$scheduled = array();
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( dirname( __DIR__ ) . '/src', FilesystemIterator::SKIP_DOTS ) ) as $file ) {
	preg_match_all( "/const (?:\\w+ )?\\w*HOOK\\w*\\s*=\\s*'(imagina_player_[a-z_]+)'/", (string) file_get_contents( (string) $file ), $m );
	$scheduled = array_merge( $scheduled, $m[1] );
}
check( 'none that the code knows of was missed', count( $scheduled ) >= 6 && array() === array_diff( $scheduled, $unscheduled ), implode( ' ', array_diff( $scheduled, $unscheduled ) ) );

echo PHP_EOL . '# A vault that still holds a file keeps its rules' . PHP_EOL;

make_vault( $vault, true );

$removed = imagina_player_remove_empty_vault( $vault );

check( 'the script says it did not remove it', false === $removed );
check( 'the file is still there', is_file( $vault . '/2026/09/left-behind.mp3' ) );
check( 'so are the deny rules beside it', is_file( $vault . '/.htaccess' ) && is_file( $vault . '/index.php' ) && is_file( $vault . '/web.config' ), implode( ' ', tree( $vault ) ) );
check( 'the folder that was empty is gone', ! is_dir( $vault . '/empty' ) );

// Clean up after ourselves, whatever happened above.
foreach ( array_reverse( tree( $vault ) ) as $entry ) {
	$path = $vault . '/' . $entry;
	is_dir( $path ) ? rmdir( $path ) : unlink( $path );
}
@rmdir( $vault );
@rmdir( $uploads );

echo PHP_EOL . '# A network: every site, not only the main one' . PHP_EOL;

/*
 * In its own process, because the script declares functions and can only be
 * loaded once per run.
 */
$probe = sprintf(
	'require %s; define( "WP_UNINSTALL_PLUGIN", true ); $GLOBALS["stub_uploads_dir"] = sys_get_temp_dir() . "/imgp-ms-" . getmypid(); $GLOBALS["stub_sites"] = array( 1, 2, 5 ); $GLOBALS["stub_deleted_options"] = array(); require %s; echo json_encode( array( "switches" => $GLOBALS["stub_blog_switches"] ?? array() ) );',
	var_export( __DIR__ . '/bootstrap.php', true ),
	var_export( dirname( __DIR__ ) . '/uninstall.php', true )
);
$ran = json_decode( (string) shell_exec( 'php -r ' . escapeshellarg( $probe ) . ' 2>&1' ), true );

check( 'each site of the network is cleaned in turn', array( 1, 2, 5 ) === ( $ran['switches'] ?? null ), wp_json_encode( $ran ) );

echo PHP_EOL;
if ( $failures > 0 ) {
	echo "{$failures} check(s) failed." . PHP_EOL;
	exit( 1 );
}
echo 'All uninstall checks passed.' . PHP_EOL;
