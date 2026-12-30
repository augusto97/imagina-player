<?php
/**
 * The Spanish of Latin America, and who gets it.
 *
 * WordPress asks for one file per country and shows English when there is
 * none. The plugin shipped the one for Spain, so a site in Colombia had its
 * dashboard in Spanish and this plugin in English. What is checked here is
 * that every country ends up with a file, that it is the right one, and that
 * the words in it are not Spain's.
 */

require __DIR__ . '/bootstrap.php';

use ImaginaPlayer\Support\Translations;

$root      = dirname( __DIR__ );
$languages = $root . '/languages/';
$failures  = 0;

function check( string $label, bool $ok, string $detail = '' ): void {
	global $failures;
	if ( ! $ok ) { $failures++; }
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : "  [{$detail}]" ) . PHP_EOL;
}

if ( ! function_exists( 'wp_normalize_path' ) ) {
	function wp_normalize_path( $path ) {
		return str_replace( '\\', '/', (string) $path );
	}
}

$lang_dir = sys_get_temp_dir() . '/imgp-lang-' . getmypid();
mkdir( $lang_dir . '/plugins', 0700, true );
defined( 'WP_LANG_DIR' ) || define( 'WP_LANG_DIR', $lang_dir );

echo PHP_EOL . '# The file is what the tool makes of the one for Spain' . PHP_EOL;

require $root . '/bin/make-es-419.php';

$spain   = (string) file_get_contents( $languages . 'imagina-player-es_ES.po' );
$america = (string) file_get_contents( $languages . 'imagina-player-es_419.po' );

check( 'es_419.po is up to date (php bin/make-es-419.php)', imgp_latam_po( $spain ) === $america );
check( 'its header says which language it is', str_contains( $america, 'Language: es_419' ) );

preg_match_all( '/^(?:msgctxt|msgid|msgid_plural) .*$/m', $spain, $a );
preg_match_all( '/^(?:msgctxt|msgid|msgid_plural) .*$/m', $america, $b );
check( 'it answers to the same strings', $a[0] === $b[0] && count( $a[0] ) > 1000 );

preg_match_all( '/^msgstr(?:\[\d\])? "(.+)"$/m', $spain, $a );
preg_match_all( '/^msgstr(?:\[\d\])? "(.+)"$/m', $america, $b );
$broken = array();

foreach ( $a[1] as $i => $text ) {
	preg_match_all( '/%(?:\d\$)?[ds%]|https?:\S+|imagina_\w+/', $text, $was );
	preg_match_all( '/%(?:\d\$)?[ds%]|https?:\S+|imagina_\w+/', $b[1][ $i ] ?? '', $is );

	if ( $was[0] !== $is[0] ) {
		$broken[] = $b[1][ $i ] ?? '';
	}
}

check( 'with its placeholders, addresses and names of filters', array() === $broken, $broken[0] ?? '' );

$sold = (string) file_get_contents( $languages . 'imagina-player-es_419.mo' );
$gone = array_filter( $b[1], static fn( string $text ): bool => ! str_contains( $sold, stripcslashes( $text ) ) );
check( 'the compiled file has every sentence (php bin/make-mo.php)', array() === $gone, (string) reset( $gone ) );

$panel = 0;

foreach ( array( 'build/editor.js', 'build/admin.js' ) as $bundle ) {
	$json   = json_decode( (string) @file_get_contents( $languages . 'imagina-player-es_419-' . md5( $bundle ) . '.json' ), true );
	$first  = json_decode( (string) @file_get_contents( $languages . 'imagina-player-es_ES-' . md5( $bundle ) . '.json' ), true );
	$panel += is_array( $json ) && array_keys( $json['locale_data']['messages'] ) === array_keys( $first['locale_data']['messages'] ?? array() ) ? 1 : 0;
}

check( 'and the editor and the panel have theirs, string for string', 2 === $panel );

echo PHP_EOL . '# In its words' . PHP_EOL;

$left = array();

foreach ( $b[1] as $text ) {
	if ( preg_match( '/v[í]deo|móvil|pódcast|(?<!ir )\ben directo\b|\bcaduc|añad|alojamiento|\bpuls[aeo]|visionado|\btele\b|descodif|\bicono|\bemails?\b|\bsólo\b|\bpresets?\b|ordenador|fichero|\bcog[ei]|\bvosotros|\bvuestr/iu', $text ) ) {
		$left[] = $text;
	}
}

check( 'nothing is left that only Spain says', array() === $left, implode( ' | ', array_slice( $left, 0, 3 ) ) );
check( 'a capital stays a capital', 'Agregar un video en vivo' === imgp_latam( 'Añadir un vídeo en directo' ) );
check( 'a word inside another is left alone', 'acceso directo, ir directo al ícono' === imgp_latam( 'acceso directo, ir directo al icono' ) );
check( 'and what a plural keeps, it keeps', 'De %s vistas.' === imgp_latam( 'De %s visionados.' ) );

echo PHP_EOL . '# Who gets it' . PHP_EOL;

$t      = new Translations();
$mo     = static fn( string $locale ): string => basename( $t->catalogue( $languages . "imagina-player-{$locale}.mo", 'imagina-player' ) );
$md5    = md5( 'build/admin.js' );
$script = static fn( string $locale ): string => $t->script( $languages . "imagina-player-{$locale}-{$md5}.json", 'imagina-player-admin', 'imagina-player' );

foreach ( array( 'es_CO', 'es_MX', 'es_AR', 'es_CL', 'es_PE', 'es_VE', 'es_EC', 'es_UY', 'es_CR', 'es_GT', 'es_PR', 'es_DO', 'es' ) as $locale ) {
	check(
		"{$locale} reads the Spanish of Latin America, in PHP and in the panel",
		'imagina-player-es_419.mo' === $mo( $locale ) && "imagina-player-es_419-{$md5}.json" === basename( $script( $locale ) ),
		$mo( $locale ) . ' ' . basename( $script( $locale ) )
	);
}

check( 'Spain keeps its own', 'imagina-player-es_ES.mo' === $mo( 'es_ES' ) && "imagina-player-es_ES-{$md5}.json" === basename( $script( 'es_ES' ) ) );

foreach ( array( 'pt_BR', 'en_GB', 'et', 'est' ) as $locale ) {
	check( "{$locale} is not Spanish", "imagina-player-{$locale}.mo" === $mo( $locale ) );
}

$other = $languages . 'other-es_CO.mo';
check( 'another plugin’s file is not touched', $other === $t->catalogue( $other, 'other' ) && $other === $t->catalogue( $other, 'imagina-player' ) );
check( 'nor anything that is not a file', false === $t->script( false, 'x', 'imagina-player' ) && null === $t->catalogue( null, 'imagina-player' ) );

$own = WP_LANG_DIR . '/plugins/imagina-player-es_CO.mo';
check( 'a file asked for in the site’s own folder is not swapped', $own === $t->catalogue( $own, 'imagina-player' ) );

$own = WP_LANG_DIR . "/plugins/imagina-player-es_CO-{$md5}.json";
file_put_contents( $own, '{}' );
check( 'and a translation the site keeps there wins in the panel too', $own === $script( 'es_CO' ) );
unlink( $own );
@rmdir( $lang_dir . '/plugins' );
@rmdir( $lang_dir );

$asks = $languages . "imagina-player-es_CO-some-handle.json";
check( 'a file nobody has stays as asked, for WordPress to go on looking', $asks === $t->script( $asks, 'some-handle', 'imagina-player' ) );

echo PHP_EOL . '# It is switched on' . PHP_EOL;

check( 'the plugin starts it', str_contains( (string) file_get_contents( $root . '/src/Plugin.php' ), 'new Support\Translations()' ) );

echo PHP_EOL . ( $failures ? "{$failures} failed" : 'All good' ) . PHP_EOL;
exit( $failures ? 1 : 0 );
