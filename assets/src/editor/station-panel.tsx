/**
 * A radio station: what an audio block needs to know when its address is a
 * broadcast rather than a file.
 */

import { PanelBody, TextControl, ToggleControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

interface StationPanelProps {
	attributes: Record< string, unknown >;
	setAttributes: ( next: Record< string, unknown > ) => void;
	skin: string;
}

export function StationPanel( {
	attributes,
	setAttributes,
	skin,
}: StationPanelProps ) {
	const station = Boolean( attributes.station );
	const button = 'button' === skin;

	return (
		<PanelBody
			title={ __( 'Radio station', 'imagina-player' ) }
			initialOpen={ station }
		>
			<ToggleControl
				__nextHasNoMarginBottom
				label={ __( 'This is a live station', 'imagina-player' ) }
				checked={ station }
				onChange={ ( value: boolean ) =>
					setAttributes( { station: value } )
				}
				help={ __(
					'For the address of a radio station. It shows that it is live in place of the bar and the times, and leaves out what a broadcast has no use for.',
					'imagina-player'
				) }
			/>

			{ station && (
				<>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __(
							'Show the song that is playing',
							'imagina-player'
						) }
						checked={ false !== attributes.showSong }
						onChange={ ( value: boolean ) =>
							setAttributes( { showSong: value } )
						}
						help={
							button
								? __(
										'As the button’s tooltip and on the screen of a locked phone. Stations on Icecast and SHOUTcast say it; one that does not shows nothing.',
										'imagina-player'
								  )
								: __(
										'Beside “Live” and on the screen of a locked phone. Stations on Icecast and SHOUTcast say it; one that does not shows nothing.',
										'imagina-player'
								  )
						}
					/>
					<TextControl
						__nextHasNoMarginBottom
						type="url"
						label={ __( 'Backup address', 'imagina-player' ) }
						value={ String( attributes.backup ?? '' ) }
						onChange={ ( value: string ) =>
							setAttributes( { backup: value } )
						}
						help={ __(
							'The same station somewhere else, when it has it. When the connection drops the player reconnects by itself, and tries this one too.',
							'imagina-player'
						) }
					/>
					{ ! button && (
						<ToggleControl
							__nextHasNoMarginBottom
							label={ __(
								'Button to listen in a small window',
								'imagina-player'
							) }
							checked={ Boolean( attributes.popup ) }
							onChange={ ( value: boolean ) =>
								setAttributes( { popup: value } )
							}
							help={ __(
								'The station goes on playing there while the visitor moves around the site. Not offered on a player that is not for everybody.',
								'imagina-player'
							) }
						/>
					) }
				</>
			) }
		</PanelBody>
	);
}
