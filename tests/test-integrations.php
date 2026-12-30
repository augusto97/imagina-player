<?php
/**
 * Sending captured addresses on: Mailchimp, Brevo, MailerLite, FluentCRM and a
 * webhook.
 *
 * Each service is only worth connecting if what is sent is what that service
 * expects — its address, its method, its way of saying who is asking — and
 * if a key, once saved, never comes back to the browser. And none of it is
 * worth a lost address: what fails is tried again, and what is captured is
 * kept here before anything is sent anywhere.
 */

require __DIR__ . '/bootstrap.php';

use ImaginaPlayer\Leads\Delivery;
use ImaginaPlayer\Leads\Integrations;
use ImaginaPlayer\Leads\LeadRepository;
use ImaginaPlayer\Rest\IntegrationsController;
use ImaginaPlayer\Rest\LeadController;

$failures = 0;
function check( string $label, bool $ok, string $detail = '' ): void {
	global $failures;
	if ( ! $ok ) { $failures++; }
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : "  [{$detail}]" ) . PHP_EOL;
}

/** The requests made since the last call, and forget them. */
function sent(): array {
	$sent                            = $GLOBALS['stub_remote_requests'] ?? array();
	$GLOBALS['stub_remote_requests'] = array();
	return $sent;
}

function answer( int $code, array $body = array() ): array {
	return array( 'code' => $code, 'headers' => array(), 'body' => (string) json_encode( $body ) );
}

$lead = array(
	'email'       => 'Ana@Example.com',
	'list'        => 'curso-gratis',
	'source_id'   => 5,
	'source_url'  => 'https://example.test/clase/',
	'position'    => 12.5,
	'captured_at' => '2026-11-11T10:00:00+00:00',
);

echo '# The settings' . PHP_EOL;

check( 'everything off to begin with', ! Integrations::any_enabled() );

Integrations::save(
	array(
		'mailchimp'  => array( 'enabled' => true, 'api_key' => ' abcdef0123456789-us21 ', 'list_id' => 'a1b2<c3>' ),
		'brevo'      => array( 'list_ids' => '3, x, 7,7 ,12' ),
		'mailerlite' => array( 'group_ids' => '117458921364260810, 5' ),
		'webhook'    => array( 'url' => 'javascript:alert(1)', 'secret' => 'shh' ),
		'nonsense'   => array( 'enabled' => true ),
	)
);
$stored = Integrations::get();

check( 'a key is kept without the spaces around it', 'abcdef0123456789-us21' === $stored['mailchimp']['api_key'] );
check( 'an audience ID keeps only letters and digits', 'a1b2c3' === $stored['mailchimp']['list_id'] );
check( 'list numbers are numbers, once each', '3,7,12' === $stored['brevo']['list_ids'] );
check( 'MailerLite’s long group numbers are kept whole', '117458921364260810,5' === $stored['mailerlite']['group_ids'] );
check( 'a webhook address that is not http or https is no address', '' === $stored['webhook']['url'] );
check( 'a service nobody knows is not stored', ! isset( $stored['nonsense'] ) && ! isset( $GLOBALS['stub_options'][ Integrations::OPTION ]['nonsense'] ) );
check( 'switched on, it counts', Integrations::any_enabled() );

$admin = Integrations::for_admin();
check( 'the screen sees a key as its last four characters', '••••us21' === $admin['mailchimp']['api_key'] && true === $admin['mailchimp']['api_key_saved'] );
check( 'and a short secret as nothing of it at all', '••••' === $admin['webhook']['secret'] );
check( 'no key anywhere in what the screen is sent', ! str_contains( (string) json_encode( $admin ), 'abcdef0123456789' ) );

Integrations::save( array( 'mailchimp' => array( 'api_key' => '••••us21', 'list_id' => 'zz9' ) ) );
check( 'a key sent back as its mask is kept as it was', 'abcdef0123456789-us21' === Integrations::get()['mailchimp']['api_key'] && 'zz9' === Integrations::get()['mailchimp']['list_id'] );
Integrations::save( array( 'webhook' => array( 'secret' => '' ) ) );
check( 'an emptied one is removed', '' === Integrations::get()['webhook']['secret'] );
Integrations::save( array( 'mailchimp' => array( 'api_key' => "new-key\x01-us9" ) ) );
check( 'a new one replaces it, unprintable characters dropped', 'new-key-us9' === Integrations::get()['mailchimp']['api_key'] );

echo PHP_EOL . '# Mailchimp' . PHP_EOL;

check( 'the data centre is read off the key', 'https://us21.api.mailchimp.com/3.0' === Delivery::mailchimp_base( 'abc-us21' ) && '' === Delivery::mailchimp_base( 'nokey' ) );

$GLOBALS['stub_remote_steps'] = array( answer( 200 ), answer( 204 ) );
$result = Delivery::send( 'mailchimp', array( 'api_key' => 'abc-us21', 'list_id' => 'L1', 'double_optin' => false, 'tag_with_list' => true ), $lead );
[ $put, $tag ] = sent() + array( array(), array() );
$hash = md5( 'ana@example.com' );
check( 'added or updated in one call, by the address’s hash', 'PUT' === ( $put['args']['method'] ?? '' ) && "https://us21.api.mailchimp.com/3.0/lists/L1/members/{$hash}" === ( $put['url'] ?? '' ), (string) ( $put['url'] ?? '' ) );
check( 'subscribed straight away', 'subscribed' === ( json_decode( (string) ( $put['args']['body'] ?? '' ), true )['status_if_new'] ?? '' ) );
check( 'with the key as basic authentication', 'Basic ' . base64_encode( 'imagina-player:abc-us21' ) === ( $put['args']['headers']['Authorization'] ?? '' ) );
check( 'then tagged with the gate’s list name', "https://us21.api.mailchimp.com/3.0/lists/L1/members/{$hash}/tags" === ( $tag['url'] ?? '' ) && 'curso-gratis' === ( json_decode( (string) ( $tag['args']['body'] ?? '' ), true )['tags'][0]['name'] ?? '' ) );
check( 'and it says so', true === $result['ok'] );

$GLOBALS['stub_remote_steps'] = array( answer( 200 ) );
Delivery::send( 'mailchimp', array( 'api_key' => 'abc-us21', 'list_id' => 'L1', 'double_optin' => true, 'tag_with_list' => false ), $lead );
$calls = sent();
check( 'double opt-in leaves them pending until they confirm', 'pending' === ( json_decode( (string) ( $calls[0]['args']['body'] ?? '' ), true )['status_if_new'] ?? '' ) );
check( 'no tag when asked for none', 1 === count( $calls ) );

$GLOBALS['stub_remote_steps'] = array( answer( 400, array( 'title' => 'Invalid Resource', 'detail' => 'Ana@Example.com looks fake or invalid' ) ) );
$refused = Delivery::send( 'mailchimp', array( 'api_key' => 'abc-us21', 'list_id' => 'L1', 'double_optin' => false, 'tag_with_list' => true ), $lead );
sent();
check( 'a refusal comes back in the service’s own words', false === $refused['ok'] && str_contains( $refused['message'], 'looks fake or invalid' ) );

echo PHP_EOL . '# Brevo' . PHP_EOL;

$GLOBALS['stub_remote_steps'] = array( answer( 201 ) );
$brevo = Delivery::send( 'brevo', array( 'api_key' => 'xkeysib-1', 'list_ids' => '3,7' ), $lead );
$call  = sent()[0] ?? array();
$body  = json_decode( (string) ( $call['args']['body'] ?? '' ), true );
check( 'a contact, created or updated', 'https://api.brevo.com/v3/contacts' === ( $call['url'] ?? '' ) && 'POST' === ( $call['args']['method'] ?? '' ) && true === ( $body['updateEnabled'] ?? null ) );
check( 'in the lists given, as numbers', array( 3, 7 ) === ( $body['listIds'] ?? null ) );
check( 'with the key in Brevo’s own header', 'xkeysib-1' === ( $call['args']['headers']['api-key'] ?? '' ) && true === $brevo['ok'] );

echo PHP_EOL . '# MailerLite' . PHP_EOL;

$GLOBALS['stub_remote_steps'] = array( answer( 200 ) );
Delivery::send( 'mailerlite', array( 'api_key' => 'ml-token', 'group_ids' => '117458921364260810' ), $lead );
$call = sent()[0] ?? array();
$body = json_decode( (string) ( $call['args']['body'] ?? '' ), true );
check( 'a subscriber, in the groups given', 'https://connect.mailerlite.com/api/subscribers' === ( $call['url'] ?? '' ) && array( '117458921364260810' ) === ( $body['groups'] ?? null ) );
check( 'with the token as a bearer', 'Bearer ml-token' === ( $call['args']['headers']['Authorization'] ?? '' ) );

echo PHP_EOL . '# FluentCRM' . PHP_EOL;

check( 'not there, it says so', false === Delivery::send( 'fluentcrm', array( 'list_ids' => '', 'tag_ids' => '', 'double_optin' => false ), $lead )['ok'] );

final class FakeContact {
	public string $status;
	public bool $mailed = false;
	public function __construct( string $status ) { $this->status = $status; }
	public function sendDoubleOptinEmail(): void { $this->mailed = true; }
}
final class FakeContacts {
	public function createOrUpdate( array $data ) { $GLOBALS['fluent_calls'][] = $data; return $GLOBALS['fluent_contact'] = new FakeContact( $data['status'] ); }
}
// Declared here, not hoisted to the top of the file: until now it was not there.
if ( ! function_exists( 'FluentCrmApi' ) ) {
	function FluentCrmApi( $what ) { return new FakeContacts(); }
}

$fluent = Delivery::send( 'fluentcrm', array( 'list_ids' => '1,4', 'tag_ids' => '2', 'double_optin' => true ), $lead );
$data   = $GLOBALS['fluent_calls'][0] ?? array();
check( 'a contact on this site, with its lists and tags', 'ana@example.com' === strtolower( (string) ( $data['email'] ?? '' ) ) && array( 1, 4 ) === ( $data['lists'] ?? null ) && array( 2 ) === ( $data['tags'] ?? null ) );
check( 'pending, and sent FluentCRM’s own confirmation', 'pending' === ( $data['status'] ?? '' ) && true === $GLOBALS['fluent_contact']->mailed && true === $fluent['ok'] );
check( 'no request leaves the site for it', array() === sent() );

echo PHP_EOL . '# Webhook' . PHP_EOL;

$GLOBALS['stub_remote_steps'] = array( answer( 200 ) );
Delivery::send( 'webhook', array( 'url' => 'https://hooks.example.com/catch', 'secret' => 'shh' ), $lead );
$call = sent()[0] ?? array();
$raw  = (string) ( $call['args']['body'] ?? '' );
$body = json_decode( $raw, true );
check( 'a POST of JSON to the address given', 'https://hooks.example.com/catch' === ( $call['url'] ?? '' ) && 'POST' === ( $call['args']['method'] ?? '' ) && 'application/json' === ( $call['args']['headers']['Content-Type'] ?? '' ) );
check( 'with the address, the list, the page and the second', 'lead.captured' === ( $body['event'] ?? '' ) && 'curso-gratis' === ( $body['list'] ?? '' ) && 'https://example.test/clase/' === ( $body['source_url'] ?? '' ) && 12.5 === (float) ( $body['position'] ?? 0 ) && '2026-11-11T10:00:00+00:00' === ( $body['captured_at'] ?? '' ) );
check( 'signed with the secret, so the receiver can tell it is genuine', 'sha256=' . hash_hmac( 'sha256', $raw, 'shh' ) === ( $call['args']['headers']['X-Imagina-Signature'] ?? '' ) );

$GLOBALS['stub_remote_steps'] = array( answer( 200 ) );
Delivery::send( 'webhook', array( 'url' => 'https://hooks.example.com/catch', 'secret' => '' ), $lead );
check( 'and not signed when there is no secret', ! isset( ( sent()[0] ?? array() )['args']['headers']['X-Imagina-Signature'] ) );

$GLOBALS['stub_remote_steps'] = array( new WP_Error( 'http_request_failed', 'A valid URL was not provided.' ) );
$blocked = Delivery::send( 'webhook', array( 'url' => 'http://10.0.0.5/admin', 'secret' => '' ), $lead );
sent();
check( 'a request the client refuses is a failure with its reason', false === $blocked['ok'] && 'A valid URL was not provided.' === $blocked['message'] );
check( 'made through the client that refuses private addresses', str_contains( (string) file_get_contents( dirname( __DIR__ ) . '/src/Leads/Delivery.php' ), 'wp_safe_remote_request( $url, $args )' ) );

echo PHP_EOL . '# In the background, and again when it fails' . PHP_EOL;

/** The table, kept in an array: what each statement does, without a database. */
final class PaperLeads extends LeadRepository {
	/** @var array<int, array<string, mixed>> */
	public array $rows = array();
	/** Another worker, which takes this row first. */
	public int $taken = 0;

	public function put( string $email, string $list = '' ): int {
		$id                = count( $this->rows ) + 1;
		$this->rows[ $id ] = array( 'id' => (string) $id, 'email' => $email, 'list' => $list, 'source_id' => '5', 'source_url' => 'https://example.test/clase/', 'position' => '12.5', 'created_at' => '2026-11-11 10:00:00', 'delivery' => '', 'deliver_after' => (string) self::JUST_IN );
		return $id;
	}
	public function due( int $limit ): array {
		$due = array_filter( $this->rows, static fn( $row ) => $row['deliver_after'] >= 1 && $row['deliver_after'] <= time() );
		usort( $due, static fn( $a, $b ) => array( (int) $a['deliver_after'], (int) $a['id'] ) <=> array( (int) $b['deliver_after'], (int) $b['id'] ) );
		return array_slice( $due, 0, $limit );
	}
	public function next_due(): int {
		$times = array_filter( array_map( static fn( $row ) => (int) $row['deliver_after'], $this->rows ) );
		return array() === $times ? 0 : min( $times );
	}
	public function claim( int $id, int $seen, int $until ): bool {
		if ( $this->taken === $id ) { $this->rows[ $id ]['deliver_after'] = '0'; return false; }
		if ( $seen !== (int) $this->rows[ $id ]['deliver_after'] ) { return false; }
		$this->rows[ $id ]['deliver_after'] = (string) $until;
		return true;
	}
	public function settle( int $id, int $claimed, array $delivery, int $next ): void {
		if ( $claimed !== (int) $this->rows[ $id ]['deliver_after'] ) { return; }
		$this->rows[ $id ]['delivery']      = array() === $delivery ? '' : (string) json_encode( $delivery );
		$this->rows[ $id ]['deliver_after'] = (string) $next;
	}
	public function state( int $id, string $service ): string { return (string) ( self::delivery( $this->rows[ $id ]['delivery'] )[ $service ]['state'] ?? '' ); }
	/** As if its time had come. */
	public function ripen( int $id ): void {
		$delivery = array_map( static fn( $entry ) => array( 'at' => time() ) + $entry, self::delivery( $this->rows[ $id ]['delivery'] ) );
		// The state first, as it is written.
		$this->rows[ $id ]['delivery']      = (string) json_encode( array_map( static fn( $entry ) => array( 'state' => $entry['state'] ) + $entry, $delivery ) );
		$this->rows[ $id ]['deliver_after'] = (string) time();
	}
}

/** The deliveries scheduled, as [when, what is in the event]. */
function scheduled(): array {
	$found = array();
	foreach ( (array) ( $GLOBALS['stub_scheduled'] ?? array() ) as $index => $event ) {
		if ( Delivery::HOOK === $event[0] ) { $found[] = array( $GLOBALS['stub_scheduled_at'][ $index ] ?? 0, $event[1] ); }
	}
	return $found;
}
function forget(): void {
	$GLOBALS['stub_scheduled']    = array();
	$GLOBALS['stub_scheduled_at'] = array();
	$GLOBALS['stub_queries']      = array();
}

$GLOBALS['stub_options'][ Integrations::OPTION ] = array();
forget();
Delivery::queue( $lead );
check( 'nothing switched on, nothing queued', array() === scheduled() && array() === $GLOBALS['stub_queries'] );

Integrations::save(
	array(
		'brevo'   => array( 'enabled' => true, 'api_key' => 'xkeysib-1', 'list_ids' => '3' ),
		'webhook' => array( 'enabled' => true, 'url' => 'https://hooks.example.com/catch', 'secret' => '' ),
	)
);
forget();
Delivery::queue( array( 'email' => 'luis@example.com', 'list' => 'curso' ) );
$line = (string) ( $GLOBALS['stub_queries'][0] ?? '' );
check( 'put in line in its own row, not sent while the visitor waits', str_contains( $line, "SET delivery = '', deliver_after = 1 WHERE email = 'luis@example.com' AND list = 'curso'" ) && array() === sent(), $line );
check( 'with one event to come for it, and nobody’s address in it', 1 === count( scheduled() ) && array() === scheduled()[0][1] );

for ( $i = 0; $i < 30; $i++ ) { Delivery::queue( array( 'email' => "u{$i}@example.com", 'list' => '' ) ); }
check( 'thirty people at once are thirty rows and still one event', 31 === count( $GLOBALS['stub_queries'] ) && 1 === count( scheduled() ), (string) count( scheduled() ) );

$leads = new PaperLeads();
for ( $i = 1; $i <= 30; $i++ ) { $leads->put( "u{$i}@example.com" ); }
forget();
$GLOBALS['stub_remote_steps'] = array_fill( 0, 60, answer( 200 ) );
Delivery::run( $leads );
$calls = sent();
$there = array_filter( array_keys( $leads->rows ), static fn( $id ) => 'sent' === $leads->state( $id, 'brevo' ) && 'sent' === $leads->state( $id, 'webhook' ) );
check( 'and one run sends the thirty of them everywhere', 60 === count( $calls ) && 30 === count( $there ), count( $calls ) . ' ' . count( $there ) );
check( 'after which there is nothing left to come for', array() === scheduled() && 0 === $leads->next_due() );
Delivery::run( $leads );
check( 'and nobody is sent twice', array() === sent() );
$hook = json_decode( (string) ( array_values( array_filter( $calls, static fn( $call ) => str_contains( $call['url'], 'hooks.example' ) ) )[0]['args']['body'] ?? '' ), true );
check( 'with the moment and the place it was captured', '2026-11-11T10:00:00+00:00' === ( $hook['captured_at'] ?? '' ) && 5 === ( $hook['source_id'] ?? 0 ) && 12.5 === (float) ( $hook['position'] ?? 0 ), (string) json_encode( $hook ) );

$leads = new PaperLeads();
$id    = $leads->put( 'luis@example.com' );
forget();
$now                          = time();
$GLOBALS['stub_remote_steps'] = array( answer( 503 ), answer( 200 ) );
Delivery::run( $leads );
sent();
check( 'what failed is tried again, and only that', 'waiting' === $leads->state( $id, 'brevo' ) && 'sent' === $leads->state( $id, 'webhook' ), $leads->rows[ $id ]['delivery'] );
check( 'in five minutes', 1 === count( scheduled() ) && abs( scheduled()[0][0] - ( $now + 300 ) ) <= 2 );

$tries = array();
foreach ( array( 1800, 7200, 0 ) as $wait ) {
	$leads->ripen( $id );
	forget();
	$GLOBALS['stub_remote_steps'] = array( answer( 503 ) );
	$now = time();
	Delivery::run( $leads );
	$tries[] = array( count( sent() ), 0 === $wait ? array() === scheduled() : abs( ( scheduled()[0][0] ?? 0 ) - ( $now + $wait ) ) <= 2 );
}
check( 'then in half an hour, in two hours, and then left', array( array( 1, true ), array( 1, true ), array( 1, true ) ) === $tries && 'failed' === $leads->state( $id, 'brevo' ), (string) json_encode( $tries ) );
check( 'with the reason written beside it', '' !== ( LeadRepository::delivery( $leads->rows[ $id ]['delivery'] )['brevo']['message'] ?? '' ) );

$log = $GLOBALS['stub_options'][ Delivery::LOG ] ?? array();
check( 'the last result of each service is kept for the screen', false === ( $log['brevo']['ok'] ?? null ) && 4 === ( $log['brevo']['attempt'] ?? 0 ) && true === ( $log['webhook']['ok'] ?? null ) );
check( 'without a second copy of the address', 'l…@example.com' === ( $log['webhook']['email'] ?? '' ) );

$leads->rows[ $id ]['deliver_after'] = (string) LeadRepository::AGAIN;
$GLOBALS['stub_remote_steps']        = array( answer( 200 ) );
Delivery::run( $leads );
$calls = sent();
check( 'sent again by hand, to the one that never got it', 1 === count( $calls ) && str_contains( $calls[0]['url'], 'brevo' ) && 'sent' === $leads->state( $id, 'brevo' ) );

$leads = new PaperLeads();
$leads->put( 'uno@example.com' );
$leads->put( 'dos@example.com' );
$leads->put( 'tres@example.com' );
$GLOBALS['stub_remote_steps'] = array( new WP_Error( 'http_request_failed', 'Operation timed out' ), answer( 200 ), answer( 200 ), answer( 200 ) );
Delivery::run( $leads );
$calls = sent();
check( 'a service that does not answer is asked once a run, and the other is not kept waiting', 4 === count( $calls ) && 'sent' === $leads->state( 3, 'webhook' ) && 'waiting' === $leads->state( 3, 'brevo' ), (string) count( $calls ) );
check( 'which is not a try lost for the rest', 1 === ( LeadRepository::delivery( $leads->rows[1]['delivery'] )['brevo']['tries'] ?? -1 ) && 0 === ( LeadRepository::delivery( $leads->rows[3]['delivery'] )['brevo']['tries'] ?? -1 ) );

$leads = new PaperLeads();
$leads->put( 'uno@example.com' );
$leads->put( 'dos@example.com' );
$leads->taken                 = 1;
$GLOBALS['stub_remote_steps'] = array( answer( 200 ), answer( 200 ) );
Delivery::run( $leads );
check( 'one another run has taken is left to it', 2 === count( sent() ) && '' === $leads->rows[1]['delivery'] );

$GLOBALS['stub_options'][ Integrations::OPTION ]['brevo']['enabled'] = false;
$row = $leads->rows[2];
$row['delivery']      = '{"brevo":{"state":"waiting","tries":1,"at":1,"message":"x"},"webhook":{"state":"sent","tries":1,"at":1,"message":""}}';
$row['deliver_after'] = (string) time();
[ $after, $next ] = Delivery::deliver( $row );
check( 'a service switched off since is not sent to, nor waited for', array() === sent() && 0 === $next && ! isset( $after['brevo'] ) && 'sent' === ( $after['webhook']['state'] ?? '' ) );

echo PHP_EOL . '# Captured, then queued' . PHP_EOL;

forget();
$response = ( new LeadController() )->capture( new WP_REST_Request( array( 'email' => 'eva@example.com', 'list' => 'webinar', 'source' => 9, 'at' => 30 ), array( 'referer' => 'https://example.test/webinar/' ) ) );
$line     = array_values( array_filter( $GLOBALS['stub_queries'], static fn( $q ) => str_contains( (string) $q, 'deliver_after = 1' ) ) );
check( 'an address captured is put in line for the services', ! is_wp_error( $response ) && 1 === count( $line ) && str_contains( $line[0], "email = 'eva@example.com' AND list = 'webinar'" ) && 1 === count( scheduled() ) );

forget();
( new LeadController() )->capture( new WP_REST_Request( array( 'email' => 'bot@example.com', 'website' => 'http://spam' ) ) );
check( 'what the honeypot catches goes nowhere', array() === scheduled() && array() === $GLOBALS['stub_queries'] );

forget();
( new Delivery() )->hooks();
do_action( Delivery::OLD_HOOK, array( 'email' => 'viejo@example.com', 'list' => 'curso' ), array( 'webhook' ), 2 );
check( 'one queued by the version before is not lost by updating', str_contains( (string) ( $GLOBALS['stub_queries'][0] ?? '' ), "email = 'viejo@example.com'" ) && 1 === count( scheduled() ) );

echo PHP_EOL . '# The name of a list' . PHP_EOL;

$kept_as = static function ( string $given ): string {
	forget();
	$GLOBALS['stub_transients'] = array(); // A new visitor each time, not the same one trying again.
	$answer = ( new LeadController() )->capture( new WP_REST_Request( array( 'email' => 'eva@example.com', 'list' => $given ) ) );
	$insert = (string) ( array_values( array_filter( $GLOBALS['stub_queries'], static fn( $q ) => str_starts_with( (string) $q, 'INSERT' ) ) )[0] ?? '' );
	$line   = (string) ( array_values( array_filter( $GLOBALS['stub_queries'], static fn( $q ) => str_contains( (string) $q, 'deliver_after = 1' ) ) )[0] ?? '' );

	// The name it was stored under is the one it is put in line by, or it is
	// never sent anywhere.
	return ! is_wp_error( $answer ) && preg_match( "/VALUES \('eva@example\.com', '(.*?)', 0,/su", $insert, $m ) && str_ends_with( $line, "AND list = '{$m[1]}'" ) ? $m[1] : 'NOT STORED: ' . $insert . ' ~ ' . $line;
};

foreach ( array( 'Guía de luz', 'Niños y pingüinos', 'Formação 2026', 'Рассылка', 'ニュース', "Cafe\u{301}", 'curso-gratis_2' ) as $name ) {
	check( "“{$name}” is kept as it was written", $name === $kept_as( $name ), $kept_as( $name ) );
}

check( 'what is not a name does not get in', 'scriptalert1script httpevil' === $kept_as( "<script>alert(1)</script> \u{202E}http://evil" ), $kept_as( "<script>alert(1)</script> \u{202E}http://evil" ) );
check( 'fifty letters, and none of them cut in half', str_repeat( 'ñ', 50 ) === $kept_as( str_repeat( 'ñ', 70 ) ), $kept_as( str_repeat( 'ñ', 70 ) ) );
check( 'a name in no encoding costs the name, not the address', '' === $kept_as( "Gu\xEDa" ), $kept_as( "Gu\xEDa" ) );
$GLOBALS['stub_latin'] = true;
check( 'nor does one an old table has no room for', 'Guía ' === $kept_as( 'Guía ニュース' ), $kept_as( 'Guía ニュース' ) );
unset( $GLOBALS['stub_latin'] );

/** A site from before, with addresses under the names they were left with. */
final class Old_Site extends Stub_WPDB {
	public string $posts    = 'wp_posts';
	public string $postmeta = 'wp_postmeta';
	/** @var array<int, string> */
	public array $lists = array();
	/** @var array<int, string> */
	public array $pages = array();
	/** @var array<int, string> */
	public array $elementor = array();
	/** @var array<int, string> */
	public array $renamed = array();

	public function get_col( $query ) { return $this->lists; }

	public function get_results( $query, $output = null ) {
		$kept = str_contains( $query, 'wp_postmeta' ) ? $this->elementor : $this->pages;
		preg_match( '/id > (\d+)/i', $query, $m );
		$rows = array();
		foreach ( $kept as $index => $text ) {
			if ( $index + 1 > (int) $m[1] ) { $rows[] = array( 'id' => (string) ( $index + 1 ), 'text' => $text ); }
		}
		return array_slice( $rows, 0, 20 );
	}

	public function query( $sql ) {
		$this->renamed[] = preg_match( "/^UPDATE IGNORE wp_imagina_player_leads SET list = '(.*)' WHERE list = '(.*)'$/", $sql, $m ) ? $m[2] . ' > ' . $m[1] : $sql;
		return 3;
	}
}

$before = $GLOBALS['wpdb'];
$form   = static fn( string $name ): string => '<!-- wp:imagina/video-player ' . json_encode( array( 'layers' => array( array( 'type' => 'email', 'list' => $name ) ) ), JSON_UNESCAPED_UNICODE ) . ' /-->';
$old    = new Old_Site();
$GLOBALS['wpdb'] = $old;

$old->lists     = array( '', 'Ao nuevo', 'Curso fotos', 'Gua de luz', 'Nios', 'Rosas', 'news' );
$old->pages     = array_merge( array_fill( 0, 25, $form( 'news' ) ), array( $form( 'Guía de luz' ) . $form( 'Guía de luz' ), $form( 'Curso: fotos' ), $form( 'Niños' ), $form( 'Niéos' ), $form( 'Новости' ) ) );
$old->elementor = array( json_encode( array( array( 'widgetType' => 'imagina_audio', 'settings' => array( 'layers' => array( array( 'list' => 'Año "nuevo"' ) ) ) ) ) ) );
$moved          = ( new LeadRepository() )->give_letters_back();

check( 'a list stored without its accents gets them back from the form on the page', in_array( 'Gua de luz > Guía de luz', $old->renamed, true ), implode( ' | ', $old->renamed ) );
check( 'and from what Elementor keeps', in_array( 'Ao nuevo > Año nuevo', $old->renamed, true ), implode( ' | ', $old->renamed ) );
check( 'one that two forms could have meant, or nobody names, is left alone, and so is what was right', 2 === count( $old->renamed ) && 6 === $moved, implode( ' | ', $old->renamed ) );

$old->lists   = array( '' );
$old->renamed = array();
check( 'with no lists there is nothing to look for', 0 === ( new LeadRepository() )->give_letters_back() && array() === $old->renamed );
$GLOBALS['wpdb'] = $before;

echo PHP_EOL . '# On the leads screen' . PHP_EOL;

$GLOBALS['stub_rows'] = array( array( 'id' => '7', 'email' => 'a@example.com', 'list' => '', 'source_id' => '1', 'source_url' => '', 'position' => '0', 'created_at' => '2026-11-11 10:00:00', 'delivery' => '{"brevo":{"state":"failed","tries":4,"at":1,"message":"Key not found"}}', 'deliver_after' => '0' ) );
$listing = ( new LeadController() )->listing( new WP_REST_Request( array() ) )->get_data();
$first   = json_decode( (string) json_encode( $listing['rows'][0] ?? null ), true );
check( 'each address says where it got to, and why it did not', 'failed' === ( $first['delivery']['brevo']['state'] ?? '' ) && 'Key not found' === ( $first['delivery']['brevo']['message'] ?? '' ) && true === $listing['sending'], (string) json_encode( $first ) );
unset( $GLOBALS['stub_rows'] );

forget();
( new LeadController() )->resend( new WP_REST_Request( array( 'id' => 7 ) ) );
( new LeadController() )->resend( new WP_REST_Request( array() ) );
check( 'sent again one by one, or all of those that did not get there', str_contains( $GLOBALS['stub_queries'][0], 'deliver_after = 2 WHERE id = 7' ) && str_contains( $GLOBALS['stub_queries'][1], 'deliver_after = 2 WHERE ( delivery LIKE' ), implode( ' ~ ', $GLOBALS['stub_queries'] ) );

echo PHP_EOL . '# The screen' . PHP_EOL;

$GLOBALS['stub_routes'] = array();
( new IntegrationsController() )->register_routes();
$routes = array();
foreach ( $GLOBALS['stub_routes'] as $route ) {
	$routes[ $route[1] ] = $route[2];
}
$GLOBALS['stub_caps'] = array();
check( 'nobody but an administrator reads it', false === ( $routes['/integrations'][0]['permission_callback'] )() && false === ( $routes['/integrations/test']['permission_callback'] )() );
$GLOBALS['stub_caps'] = array( 'manage_options' );
check( 'an administrator does', true === ( $routes['/integrations'][0]['permission_callback'] )() );
check( 'only the five services and the transcription can be tried', array_merge( Delivery::SERVICES, array( 'transcription' ) ) === ( $routes['/integrations/test']['args']['service']['enum'] ?? null ) );
unset( $GLOBALS['stub_caps'] );

$read = ( new IntegrationsController() )->read()->get_data();
check( 'what it reads has no key in it, and the log beside it', ! str_contains( (string) json_encode( $read ), 'xkeysib-1' ) && isset( $read['log']['webhook'] ) && array_key_exists( 'fluentcrm', $read ) );

$GLOBALS['stub_remote_steps'] = array( answer( 200, array( 'email' => 'owner@example.com' ) ) );
Integrations::save( array( 'brevo' => array( 'api_key' => 'xkeysib-1' ) ) );
$tried = Delivery::test( 'brevo' );
$call  = sent()[0] ?? array();
check( 'trying a service asks for the account, sending nobody’s address', 'https://api.brevo.com/v3/account' === ( $call['url'] ?? '' ) && 'GET' === ( $call['args']['method'] ?? '' ) && str_contains( $tried['message'], 'owner@example.com' ) );
check( 'and a service with nothing filled in is told what is missing', false === Delivery::test( 'mailerlite' )['ok'] && array() === sent() );

echo PHP_EOL . ( $failures ? "{$failures} FAILURE(S)" : 'All checks passed.' ) . PHP_EOL;
exit( $failures ? 1 : 0 );
