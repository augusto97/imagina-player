<?php
/**
 * Writes the file sites read to know there is a new version.
 *
 *   php bin/make-update.php <commit>
 *
 * <commit> is the one on the release branch that holds the ZIP. The address
 * names it, rather than the branch, so that a site which asked yesterday can
 * still download what it was told about after another version is out.
 *
 * Everything else comes from readme.txt: what the version is, what it needs,
 * and what changed.
 */

declare( strict_types = 1 );

$commit = (string) ( $argv[1] ?? '' );

if ( ! preg_match( '/^[a-f0-9]{40}$/', $commit ) ) {
	fwrite( STDERR, "Usage: php bin/make-update.php <40-character commit>\n" );
	exit( 1 );
}

$readme = (string) file_get_contents( dirname( __DIR__ ) . '/readme.txt' );
$field  = static function ( string $name ) use ( $readme ): string {
	return preg_match( '/^' . preg_quote( $name, '/' ) . ':\s*(.+)$/m', $readme, $m ) ? trim( $m[1] ) : '';
};

$version = $field( 'Stable tag' );

// The last three versions: what is new for a site that skipped one.
$log     = (string) substr( $readme, (int) strpos( $readme, '== Changelog ==' ) );
$entries = array_slice( preg_split( '/^= (?=\d)/m', $log ) ?: array(), 1, 3 );
$html    = '';

foreach ( $entries as $entry ) {
	list( $name, $body ) = explode( "\n", $entry, 2 );

	$html .= '<h4>' . htmlspecialchars( trim( $name, " =\r" ) ) . '</h4>';

	foreach ( preg_split( '/\n\s*\n|\n(?=\* )/', trim( $body ) ) ?: array() as $line ) {
		$line  = htmlspecialchars( trim( (string) preg_replace( '/\s+/', ' ', $line ) ), ENT_NOQUOTES );
		$line  = (string) preg_replace( '/\*\*(.+?)\*\*/', '<strong>$1</strong>', $line );
		$line  = (string) preg_replace( '/`(.+?)`/', '<code>$1</code>', $line );
		$html .= '' === $line ? '' : '<p>' . (string) preg_replace( '/^\* /', '• ', $line ) . '</p>';
	}
}

echo json_encode(
	array(
		'version'      => $version,
		'package'      => "https://raw.githubusercontent.com/augusto97/imagina-player/{$commit}/imagina-player-{$version}.zip",
		'requires'     => $field( 'Requires at least' ),
		'requires_php' => $field( 'Requires PHP' ),
		'tested'       => $field( 'Tested up to' ),
		'date'         => gmdate( 'Y-m-d' ),
		'changelog'    => $html,
	),
	JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
) . "\n";
