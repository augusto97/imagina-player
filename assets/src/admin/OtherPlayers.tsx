/**
 * The players another plugin left in this site: how many, where, how each
 * will look, and a button to go on playing them here. Nothing is drawn on a
 * site that has none.
 */

import { useCopyToClipboard } from '@wordpress/compose';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { loadTakeover, setTakeover } from './api';
import type { OtherPlugin } from './api';
import { Card, Notice } from './controls';
import { PreviewFrame } from './PreviewFrame';

type OtherPlayer = OtherPlugin[ 'players' ][ number ];

const KINDS: Record< OtherPlayer[ 'kind' ], string > = {
	audio: __( 'Audio', 'imagina-player' ),
	station: __( 'Radio station', 'imagina-player' ),
	list: __( 'List', 'imagina-player' ),
	stations: __( 'List of stations', 'imagina-player' ),
};

function CopyButton( { block, title }: { block: string; title: string } ) {
	const [ copied, setCopied ] = useState( false );
	const ref = useCopyToClipboard< HTMLButtonElement >( block, () => {
		setCopied( true );
		window.setTimeout( () => setCopied( false ), 2500 );
	} );

	return (
		<button
			type="button"
			className="imgpa-btn"
			ref={ ref }
			aria-label={
				copied
					? undefined
					: sprintf(
							/* translators: %s: a player's title. */
							__( 'Copy as a block: %s', 'imagina-player' ),
							title
					  )
			}
		>
			{ copied
				? __( 'Copied', 'imagina-player' )
				: __( 'Copy as a block', 'imagina-player' ) }
		</button>
	);
}

/**
 * What one of them says for itself when it cannot be played.
 *
 * @param player One of the other plugin's.
 */
function trouble( player: OtherPlayer ): string {
	if ( player.closed ) {
		return __(
			'On SoundCloud or Google Drive, which only the other plugin could play. Upload the file to the library.',
			'imagina-player'
		);
	}

	return player.empty ? __( 'It has no file.', 'imagina-player' ) : '';
}

function Players( { plugin }: { plugin: OtherPlugin } ) {
	const [ seen, setSeen ] = useState( 0 );

	return (
		<div className="imgpa-tablewrap">
			<table className="imgpa-table imgpa-table--others">
				<thead>
					<tr>
						<th scope="col">
							{ __( 'Player', 'imagina-player' ) }
						</th>
						<th scope="col">
							{ __( 'What it is', 'imagina-player' ) }
						</th>
						<th scope="col">
							<span className="imgpa-sr">
								{ __( 'Actions', 'imagina-player' ) }
							</span>
						</th>
					</tr>
				</thead>
				{ plugin.players.map( ( player ) => {
					const title = player.title || `#${ player.id }`;
					const why = trouble( player );

					return (
						<tbody key={ player.id }>
							<tr>
								<td>{ title }</td>
								<td>
									{ KINDS[ player.kind ] }
									{ why && (
										<p className="imgpa-hint imgpa-hint--error">
											{ why }
										</p>
									) }
								</td>
								<td className="imgpa-table__actions">
									{ ! player.empty &&
										( ! player.closed ||
											'list' === player.kind ) && (
											<>
												<button
													type="button"
													className="imgpa-btn"
													aria-expanded={
														seen === player.id
													}
													aria-label={ sprintf(
														/* translators: %s: a player's title. */
														__(
															'See how it looks: %s',
															'imagina-player'
														),
														title
													) }
													onClick={ () =>
														setSeen(
															seen === player.id
																? 0
																: player.id
														)
													}
												>
													{ __(
														'See how it looks',
														'imagina-player'
													) }
												</button>{ ' ' }
												<CopyButton
													block={ player.block }
													title={ title }
												/>
											</>
										) }
								</td>
							</tr>
							{ seen === player.id && (
								<tr>
									<td colSpan={ 3 }>
										<PreviewFrame
											other={ {
												source: plugin.id,
												id: player.id,
											} }
										/>
									</td>
								</tr>
							) }
						</tbody>
					);
				} ) }
			</table>
		</div>
	);
}

function Other( {
	plugin,
	onChange,
}: {
	plugin: OtherPlugin;
	onChange: ( found: OtherPlugin[] ) => void;
} ) {
	const [ busy, setBusy ] = useState( false );
	const [ failed, setFailed ] = useState( false );
	const { name, active, since, players, pages } = plugin;
	const taken = since > 0;

	const set = ( on: boolean ): void => {
		setBusy( true );
		setFailed( false );
		setTakeover( plugin.id, on )
			.then( onChange )
			.catch( () => setFailed( true ) )
			.finally( () => setBusy( false ) );
	};

	return (
		<Card
			title={ sprintf(
				/* translators: %s: the name of another plugin. */
				__( 'Players made with %s', 'imagina-player' ),
				name
			) }
			description={ sprintf(
				/* translators: %s: the name of another plugin. */
				__(
					'Imagina Player can go on playing them once %s is switched off, without touching your pages: its blocks, its shortcodes and its Elementor widgets.',
					'imagina-player'
				),
				name
			) }
		>
			{ taken && active && (
				<Notice tone="info">
					{ sprintf(
						/* translators: %s: the name of another plugin. */
						__(
							'Copied. Now switch %s off in Plugins: from then on its players are played here. If you switch it on again, everything goes back to how it was.',
							'imagina-player'
						),
						name
					) }
				</Notice>
			) }

			{ taken && ! active && (
				<Notice tone="good">
					{ sprintf(
						/* translators: %s: the name of another plugin. */
						__(
							'%s is off and Imagina Player plays its players. It can be deleted.',
							'imagina-player'
						),
						name
					) }
				</Notice>
			) }

			{ 0 === players.length && pages.length > 0 && (
				<Notice tone="warn">
					{ sprintf(
						/* translators: %s: the name of another plugin. */
						__(
							'There are pages with players of %s, but none of those it had saved. Only the ones written whole in the page can be played.',
							'imagina-player'
						),
						name
					) }
				</Notice>
			) }

			{ players.length > 0 && <Players plugin={ plugin } /> }

			{ pages.length > 0 && (
				<details className="imgpa-pages">
					<summary>
						{ plugin.more
							? sprintf(
									/* translators: %d: how many pages. */
									__(
										'More than %d pages have one',
										'imagina-player'
									),
									pages.length
							  )
							: sprintf(
									/* translators: %d: how many pages. */
									_n(
										'%d page has one',
										'%d pages have one',
										pages.length,
										'imagina-player'
									),
									pages.length
							  ) }
					</summary>
					<ul>
						{ pages.map( ( page, index ) => (
							<li key={ index }>
								{ page.url ? (
									<a
										href={ page.url }
										target="_blank"
										rel="noreferrer"
									>
										{ page.title }
									</a>
								) : (
									page.title
								) }
							</li>
						) ) }
					</ul>
				</details>
			) }

			<div className="imgpa-row">
				{ ! taken && (
					<button
						type="button"
						className="imgpa-btn imgpa-btn--primary"
						disabled={ busy }
						onClick={ () => set( true ) }
					>
						{ __(
							'Play them with Imagina Player',
							'imagina-player'
						) }
					</button>
				) }
				{ taken && active && (
					<>
						<a className="imgpa-btn" href="plugins.php">
							{ __( 'Open Plugins', 'imagina-player' ) }
						</a>
						<button
							type="button"
							className="imgpa-btn"
							disabled={ busy }
							onClick={ () => set( true ) }
						>
							{ __( 'Copy them again', 'imagina-player' ) }
						</button>
					</>
				) }
				{ taken && (
					<button
						type="button"
						className="imgpa-btn imgpa-btn--danger"
						disabled={ busy }
						onClick={ () => set( false ) }
					>
						{ __( 'Stop playing them here', 'imagina-player' ) }
					</button>
				) }
				{ failed && (
					<span className="imgpa-hint imgpa-hint--error" role="alert">
						{ __( 'It could not be saved.', 'imagina-player' ) }
					</span>
				) }
			</div>
		</Card>
	);
}

export function OtherPlayers() {
	const [ found, setFound ] = useState< OtherPlugin[] >( [] );

	useEffect( () => {
		loadTakeover()
			.then( setFound )
			// The rest of this screen does not depend on it.
			.catch( () => undefined );
	}, [] );

	return (
		<>
			{ found.map( ( plugin ) => (
				<Other
					key={ plugin.id }
					plugin={ plugin }
					onChange={ setFound }
				/>
			) ) }
		</>
	);
}
