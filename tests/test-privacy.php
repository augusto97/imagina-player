<?php
/**
 * What a site owes the person who gave it an address.
 *
 * WordPress has two screens for it, Export Personal Data and Erase Personal
 * Data, and a plugin that keeps somebody's address without telling them is
 * a site answering "that is all we have" when it is not.
 */

require __DIR__ . '/bootstrap.php';

use ImaginaPlayer\Leads\Privacy;
use ImaginaPlayer\Player\CourseProgress;
use ImaginaPlayer\Rest\SettingsController;
use ImaginaPlayer\Settings;
use ImaginaPlayer\Stats\Stats;

$failures = 0;
function check( string $label, bool $ok, string $detail = '' ): void {
	global $failures;
	if ( ! $ok ) { $failures++; }
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : "  [{$detail}]" ) . PHP_EOL;
}

function get_user_by( $by, $value ) {
	return 'ana@example.test' === $value ? (object) array( 'ID' => 7 ) : false;
}

function delete_user_meta( $id, $key ) {
	$had = isset( $GLOBALS['stub_user_meta'][ $id ][ $key ] );
	unset( $GLOBALS['stub_user_meta'][ $id ][ $key ] );

	return $had;
}

function wpautop( $text ) {
	return '<p>' . str_replace( "\n\n", '</p><p>', $text ) . '</p>';
}

function wp_add_privacy_policy_content( $name, $text ) {
	$GLOBALS['policy'] = array( $name, $text );
}

/** The leads table, in a database that is really there. */
final class Real_WPDB extends Stub_WPDB {
	private PDO $db;

	public function __construct() {
		$this->db = new PDO( 'sqlite::memory:' );
		$this->db->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->db->exec( 'CREATE TABLE wp_imagina_player_leads (id INTEGER PRIMARY KEY, email TEXT COLLATE NOCASE, list TEXT, source_id INT, source_url TEXT, position REAL, created_at TEXT, delivery TEXT, deliver_after INT)' );
	}

	public function add( string $email, string $list, int $days_ago, string $delivery = '' ): void {
		$this->db->prepare( 'INSERT INTO wp_imagina_player_leads (email, list, source_id, source_url, position, created_at, delivery, deliver_after) VALUES (?, ?, 5, ?, 0, ?, ?, 0)' )
			->execute( array( $email, $list, 'https://example.test/clase/', gmdate( 'Y-m-d H:i:s', time() - $days_ago * DAY_IN_SECONDS ), $delivery ) );
	}

	/** @return array<int, string> */
	public function emails(): array {
		return $this->db->query( 'SELECT email FROM wp_imagina_player_leads ORDER BY id' )->fetchAll( PDO::FETCH_COLUMN );
	}

	public function get_results( $query, $output = null ) {
		return $this->db->query( $query )->fetchAll( PDO::FETCH_ASSOC );
	}

	public function query( $sql ) {
		return $this->db->exec( $sql );
	}

	public function delete( $table, $where, $format = null ) {
		$done = $this->db->prepare( "DELETE FROM {$table} WHERE " . implode( ' AND ', array_map( static fn( $key ) => "{$key} = ?", array_keys( $where ) ) ) );
		$done->execute( array_values( $where ) );

		return $done->rowCount();
	}
}

$db              = new Real_WPDB();
$GLOBALS['wpdb'] = $db;

$db->add( 'ana@example.test', 'curso', 400, '{"mailchimp":{"state":"sent"},"brevo":{"state":"failed"}}' );
$db->add( 'luis@example.test', 'curso', 400 );
$db->add( 'ana@example.test', 'boletin', 10 );
$db->add( 'eva@example.test', '', 10 );

echo '# What WordPress is told' . PHP_EOL;

$privacy   = new Privacy();
$exporters = $privacy->exporters( array( 'other' => array() ) );
$erasers   = $privacy->erasers( array( 'other' => array() ) );

check( 'there is somebody to ask for the addresses and for the progress', isset( $exporters['imagina-player-leads'], $exporters['imagina-player-progress'], $exporters['other'] ) );
check( 'and somebody to erase each', isset( $erasers['imagina-player-leads'], $erasers['imagina-player-progress'], $erasers['other'] ) );

$callable = true;

foreach ( array_merge( $exporters, $erasers ) as $one ) {
	$callable = $callable && ( array() === $one || is_callable( $one['callback'] ) );
}

check( 'and every one of them can be called', $callable );

echo PHP_EOL . '# Exported' . PHP_EOL;

$given = call_user_func( $exporters['imagina-player-leads']['callback'], 'ana@example.test', 1 );
$words = json_encode( $given['data'], JSON_UNESCAPED_SLASHES );

check( 'both times the address was given, and nobody else’s', 2 === count( $given['data'] ) && ! str_contains( $words, 'luis@' ) && ! str_contains( $words, 'eva@' ), $words );
check( 'with the list, the page and the date', str_contains( $words, 'curso' ) && str_contains( $words, 'https://example.test/clase/' ) && str_contains( $words, gmdate( 'Y-m-d', time() - 10 * DAY_IN_SECONDS ) ) );
check( 'and who it was sent to, not who refused it', str_contains( $words, 'Mailchimp' ) && ! str_contains( $words, 'Brevo' ) );
check( 'and that is all of it', true === $given['done'] );
check( 'somebody the site does not know has nothing', array() === Privacy::export_leads( 'nadie@example.test' )['data'] );

$GLOBALS['stub_user_meta'][7][ CourseProgress::META ] = array(
	'aprende' => array( 'w' => array( 'l1', 'l2' ), 'c' => 'l3', 'p' => 12.0, 't' => 1767225600 ),
);
$progress = Privacy::export_progress( 'ana@example.test' );
check( 'a student is told which courses and how far', str_contains( json_encode( $progress ), 'aprende' ) && str_contains( json_encode( $progress ), '2026-01-01' ), json_encode( $progress ) );
check( 'an address with no account has none', array() === Privacy::export_progress( 'eva@example.test' )['data'] );

echo PHP_EOL . '# Erased' . PHP_EOL;

$gone = Privacy::erase_leads( 'ana@example.test' );
check( 'every row of that address goes, and no other', true === $gone['items_removed'] && array( 'luis@example.test', 'eva@example.test' ) === $db->emails(), json_encode( $db->emails() ) );
check( 'and whoever answers is told where else it was sent', 1 === count( $gone['messages'] ) && str_contains( $gone['messages'][0], 'Mailchimp' ) && ! str_contains( $gone['messages'][0], 'Brevo' ), json_encode( $gone['messages'] ) );
check( 'asked again, there is nothing to remove', false === Privacy::erase_leads( 'ana@example.test' )['items_removed'] );
check( 'progress goes too', true === Privacy::erase_progress( 'ana@example.test' )['items_removed'] && array() === Privacy::export_progress( 'ana@example.test' )['data'] );

echo PHP_EOL . '# Kept no longer than the site says' . PHP_EOL;

check( 'until somebody deletes them, unless told otherwise', 0 === Settings::defaults()['leads']['keep_days'] );
Privacy::purge();
check( 'so nothing goes by itself', 2 === count( $db->emails() ) );

$settings                     = Settings::defaults();
$settings['leads']['keep_days'] = 365;
$GLOBALS['stub_options'][ Settings::OPTION_KEY ] = $settings;
Settings::flush_cache();
Privacy::purge();
check( 'a year means what is older than a year', array( 'eva@example.test' ) === $db->emails(), json_encode( $db->emails() ) );

$plugin = (string) file_get_contents( dirname( __DIR__ ) . '/src/Plugin.php' );
check( 'it runs with the daily clean-up there already is', in_array( Stats::PURGE_HOOK, ImaginaPlayer\Plugin::EVENTS, true ) && str_contains( $plugin, 'new Leads\Privacy()' ) );

$save = static function ( $days ): int {
	( new SettingsController() )->update_settings( new WP_REST_Request( array( 'leads' => array( 'keep_days' => $days ) ) ) );
	Settings::flush_cache();

	return (int) Settings::all()['leads']['keep_days'];
};

check( 'the screen saves the period', 730 === $save( 730 ) );
check( 'zero is for good', 0 === $save( 0 ) && 0 === $save( -5 ) );
check( 'less than a month is a month, so a slip does not empty the list tonight', 30 === $save( 1 ) );

// A group the screen is not sent is a screen that falls over when it is opened.
$sent    = array_keys( ( new SettingsController() )->get_settings()->get_data() );
$missing = array_diff( array_keys( Settings::defaults() ), $sent, array( 'version' ) );
check( 'and is sent every group of settings there is', array() === $missing, implode( ', ', $missing ) );

echo PHP_EOL . '# And said in the privacy policy' . PHP_EOL;

$privacy->policy();
check( 'Google Analytics is not in it when nothing is sent there', ! str_contains( $GLOBALS['policy'][1] ?? '', 'Google' ) );
check( 'a text is offered, under the plugin’s name', 'Imagina Player' === ( $GLOBALS['policy'][0] ?? '' ) );
check( 'which says how long', str_contains( $GLOBALS['policy'][1] ?? '', '30 days' ), $GLOBALS['policy'][1] ?? '' );

echo PHP_EOL . ( $failures ? "{$failures} FAILURE(S)" : 'All checks passed.' ) . PHP_EOL;
exit( $failures ? 1 : 0 );
