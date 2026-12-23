<?php
/**
 * A radio station, for the tests to tune in to.
 *
 * `php station.php <port> <log>`: one connection after another, each answered
 * according to its path, and every request's head written to the log.
 */

[ , $port, $log ] = $argv;

$server = stream_socket_server( "tcp://127.0.0.1:{$port}", $code, $why );

if ( ! $server ) {
	fwrite( STDERR, $why );
	exit( 1 );
}

$every = 4000;

/** A station's line, as it travels: its length in sixteens, and filled up. */
$line = static function ( string $text ): string {
	$sixteens = (int) ceil( strlen( $text ) / 16 );

	return chr( $sixteens ) . str_pad( $text, $sixteens * 16, "\0" );
};

$sound = str_repeat( 'x', $every );
$ok    = "HTTP/1.0 200 OK\r\nContent-Type: audio/mpeg\r\nicy-metaint: {$every}\r\n\r\n";

while ( $wire = stream_socket_accept( $server, 60 ) ) {
	stream_set_timeout( $wire, 2 );

	$head = '';

	while ( ! str_contains( $head, "\r\n\r\n" ) && false !== ( $row = fgets( $wire ) ) ) {
		$head .= $row;
	}

	file_put_contents( $log, $head, FILE_APPEND );

	$path = explode( ' ', $head )[1] ?? '/';

	$answers = array(
		'/live'     => $ok . $sound . $line( "StreamTitle='Andrés Cepeda - Día tras día';StreamUrl='';" ),
		'/latin'    => $ok . $sound . $line( mb_convert_encoding( "StreamTitle='Andrés Cepeda - Día tras día';", 'ISO-8859-1', 'UTF-8' ) ),
		// SHOUTcast's first ones did not say HTTP.
		'/old'      => "ICY 200 OK\r\nicy-metaint:{$every}\r\n\r\n" . $sound . $line( "StreamTitle='It's Oh So Quiet';StreamUrl='http://example.com';" ),
		'/between'  => $ok . $sound . $line( "StreamTitle='';" ),
		'/silent'   => "HTTP/1.0 200 OK\r\nContent-Type: audio/mpeg\r\n\r\n" . str_repeat( $sound, 3 ),
		'/chunked'  => str_replace( "\r\n\r\n", "\r\nTransfer-Encoding: chunked\r\n\r\n", $ok ) . $sound . $line( "StreamTitle='No';" ),
		'/far'      => "HTTP/1.0 200 OK\r\nicy-metaint: 99999999\r\n\r\n" . str_repeat( $sound, 100 ),
		'/moved'    => "HTTP/1.0 302 Found\r\nLocation: /live\r\n\r\n",
		'/round'    => "HTTP/1.0 302 Found\r\nLocation: /round\r\n\r\n",
		'/inside'   => "HTTP/1.0 302 Found\r\nLocation: http://localhost:{$port}/live\r\n\r\n",
		'/off'      => "HTTP/1.0 503 Service Unavailable\r\n\r\n",
	);

	@fwrite( $wire, $answers[ $path ] ?? "HTTP/1.0 404 Not Found\r\n\r\n" );
	fclose( $wire );
}
