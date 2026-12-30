<?php
/**
 * Write the Spanish of Latin America from the Spanish of Spain.
 *
 * WordPress has one Spanish per country and no way to say "any of them", so a
 * site in Colombia, Mexico or Argentina saw this plugin in English beside a
 * dashboard in Spanish. `Support\Translations` gives all of them one file, and
 * this makes it: the same sentences with the words that differ changed, so
 * nobody has to translate every new string twice.
 *
 * Usage: php bin/make-es-419.php
 *
 * To change a word, change it here and run it again — the file it writes is
 * not edited by hand, and `tests/test-translations.php` checks that it is what
 * this makes.
 */

declare( strict_types = 1 );

/*
 * In order: whole phrases first, then the words. Each is a pattern without
 * delimiters; the ones in lower case also catch the capital at the start of a
 * sentence, and keep it.
 */
const IMGP_WORDS = array(
	'en la pantalla del móvil bloqueado' => 'en la pantalla bloqueada del celular',
	'móvil(es)?\b'                       => 'celular$1',
	'una tele o un altavoz'              => 'un televisor o un altavoz',
	'en la tele\b'                       => 'en la TV',
	'cuenta atrás'                       => 'cuenta regresiva',
	'la rejilla'                         => 'la cuadrícula',
	'analíticas'                         => 'estadísticas',
	'un plano claro y cargado'           => 'una toma clara y cargada',
	'un plano de producto'               => 'una toma de producto',
	'anchura'                            => 'ancho',
	'su estribillo'                      => 'su coro',
	'el mando del volumen'               => 'el control del volumen',
	'emisión HLS'                        => 'transmisión HLS',
	'emisiones HLS'                      => 'transmisiones HLS',
	'en una emisión\b'                   => 'en una transmisión',
	'en directo'                         => 'en vivo',

	'visionados suficientes'             => 'suficientes vistas',
	'%s visionado(s?)\b'                 => '%s vista$1',
	'pulsaciones'                        => 'clics',
	'las capas pulsadas'                 => 'los clics en las capas',
	'capas pulsadas'                     => 'clics en capas',
	'qué capas pulsaron'                 => 'en qué capas hicieron clic',
	'un punto que pulsar'                => 'un punto para tocar',
	'pulsar una línea'                   => 'tocar una línea',
	'pulsa reproducir'                   => 'presiona reproducir',
	'se pulse reproducir'                => 'se presione reproducir',

	'este alojamiento'                   => 'este hosting',
	'tu alojamiento'                     => 'tu hosting',
	'del alojamiento'                    => 'del hosting',

	'ha caducado'                        => 'venció',
	'caducado'                           => 'vencido',
	'caduca(n?)\b'                       => 'vence$1',

	'añadid([oa]s?)\b'                   => 'agregad$1',
	'añadir'                             => 'agregar',
	'añada'                              => 'agregue',
	'añade'                              => 'agrega',

	'descodific'                         => 'decodific',
	'icono(s?)\b'                        => 'ícono$1',
	'pódcast'                            => 'podcast',
	'vídeo'                              => 'video',
	'sólo\b'                             => 'solo',
);

/** One sentence, in the words of Latin America. */
function imgp_latam( string $text ): string {
	foreach ( IMGP_WORDS as $from => $to ) {
		$text = (string) preg_replace_callback(
			'/(?<!\pL)' . $from . '/iu',
			static function ( array $m ) use ( $to ): string {
				$new   = (string) preg_replace_callback( '/\$(\d)/', static fn( $n ) => $m[ (int) $n[1] ] ?? '', $to );
				$first = mb_substr( $m[0], 0, 1 );

				return mb_strtoupper( $first ) === $first && mb_strtolower( $first ) !== $first
					? mb_strtoupper( mb_substr( $new, 0, 1 ) ) . mb_substr( $new, 1 )
					: $new;
			},
			$text
		);
	}

	return $text;
}

/** The whole catalogue: only the translations change, never what they answer to. */
function imgp_latam_po( string $po ): string {
	$po = str_replace(
		array( '"Language: es_ES\n"', '"Language-Team: Español\n"' ),
		array( '"Language: es_419\n"', '"Language-Team: Español de América\n"' ),
		$po
	);

	return (string) preg_replace_callback(
		'/^(msgstr(?:\[\d\])? ")(.+)("\r?)$/mu',
		static fn( array $m ): string => $m[1] . imgp_latam( $m[2] ) . $m[3],
		$po
	);
}

if ( realpath( (string) ( $_SERVER['SCRIPT_FILENAME'] ?? '' ) ) === __FILE__ ) {
	$languages = dirname( __DIR__ ) . '/languages/';
	$source    = (string) file_get_contents( $languages . 'imagina-player-es_ES.po' );

	file_put_contents( $languages . 'imagina-player-es_419.po', imgp_latam_po( $source ) );

	echo "Wrote languages/imagina-player-es_419.po\n";
}
