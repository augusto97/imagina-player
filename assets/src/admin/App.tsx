import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import { loadSettings, saveIntegrations, saveSettings } from './api';
import type { IntegrationsPayload } from './api';
import {
	AdvancedPanel,
	BrandingPanel,
	MetadataPanel,
	ProtectionPanel,
	VideoPanel,
	WaveformsPanel,
} from './panels';
import { IntegrationsPanel } from './IntegrationsPanel';
import { LeadsPanel } from './LeadsPanel';
import { OtherPlayers } from './OtherPlayers';
import { PresetsPanel } from './PresetsPanel';
import { StatsPanel } from './StatsPanel';
import type { Preset, SettingsPayload } from './types';

type Section =
	| 'presets'
	| 'branding'
	| 'waveforms'
	| 'video'
	| 'metadata'
	| 'protection'
	| 'stats'
	| 'leads'
	| 'integrations'
	| 'advanced';

const SECTIONS: Array< { id: Section; label: string } > = [
	{ id: 'presets', label: __( 'Presets', 'imagina-player' ) },
	{ id: 'branding', label: __( 'Branding', 'imagina-player' ) },
	{ id: 'waveforms', label: __( 'Waveforms', 'imagina-player' ) },
	{ id: 'video', label: __( 'Video', 'imagina-player' ) },
	{ id: 'metadata', label: __( 'Track details', 'imagina-player' ) },
	{ id: 'protection', label: __( 'Protection', 'imagina-player' ) },
	{ id: 'stats', label: __( 'Statistics', 'imagina-player' ) },
	{ id: 'leads', label: __( 'Emails', 'imagina-player' ) },
	{ id: 'integrations', label: __( 'Integrations', 'imagina-player' ) },
	{ id: 'advanced', label: __( 'Advanced', 'imagina-player' ) },
];

export function App() {
	const [ settings, setSettings ] = useState< SettingsPayload | null >(
		null
	);
	const [ section, setSection ] = useState< Section >( 'presets' );
	const [ dirty, setDirty ] = useState( false );
	const [ connections, setConnections ] =
		useState< IntegrationsPayload | null >( null );
	const [ connectionsDirty, setConnectionsDirty ] = useState( false );
	const [ saving, setSaving ] = useState( false );
	const [ message, setMessage ] = useState( '' );
	// What the site saved differently from what was on screen, and why.
	const [ adjusted, setAdjusted ] = useState< string[] >( [] );
	const [ error, setError ] = useState( '' );

	useEffect( () => {
		loadSettings()
			.then( setSettings )
			.catch( () =>
				setError(
					__( 'The settings could not be loaded.', 'imagina-player' )
				)
			);
	}, [] );

	// Leaving with unsaved changes loses them, and this screen has no autosave.
	useEffect( () => {
		if ( ! dirty && ! connectionsDirty ) {
			return;
		}

		const warn = ( event: BeforeUnloadEvent ): void => {
			event.preventDefault();
			event.returnValue = '';
		};

		window.addEventListener( 'beforeunload', warn );

		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ dirty, connectionsDirty ] );

	const patch = ( changes: Partial< SettingsPayload > ): void => {
		setSettings( ( current ) =>
			current ? { ...current, ...changes } : current
		);
		setDirty( true );
		setMessage( '' );
		setAdjusted( [] );
	};

	/** Both halves, whichever of them has changed. Says whether it worked. */
	const save = async (): Promise< boolean > => {
		if ( ! settings || ( ! dirty && ! connectionsDirty ) ) {
			return true;
		}

		setSaving( true );
		setError( '' );

		try {
			if ( connections && connectionsDirty ) {
				setConnections(
					await saveIntegrations( connections.services )
				);
				setConnectionsDirty( false );
			}

			if ( ! dirty ) {
				setAdjusted( [] );
				setMessage( __( 'Saved.', 'imagina-player' ) );

				return true;
			}

			/*
			 * Everything, not a list of groups.
			 *
			 * The list had five entries and the screen had seven groups. The
			 * Video and Track-details panels changed state, enabled the
			 * button, posted, were told "Saved.", and then had the server's
			 * unchanged copy written back over them — every edit on those two
			 * panels silently reverted, for as long as they have existed. The
			 * server ignores keys it does not know, so there is no reason to
			 * enumerate, and a list is a thing that goes stale the next time a
			 * panel is added.
			 */
			const saved = await saveSettings( settings );

			setSettings( saved );
			setDirty( false );
			setAdjusted( saved.adjusted ?? [] );
			setMessage(
				saved.adjusted?.length
					? __( 'Saved, with changes:', 'imagina-player' )
					: __( 'Saved.', 'imagina-player' )
			);

			return true;
		} catch ( failure ) {
			/*
			 * The site's own reason when it gave one — an expired session, a
			 * security plugin, a full disk — rather than the same sentence for
			 * every failure.
			 */
			const reason = ( failure as { message?: string } )?.message;

			setError(
				reason
					? sprintf(
							/* translators: %s: the reason the site gave. */
							__(
								'The settings could not be saved: %s',
								'imagina-player'
							),
							reason
					  )
					: __( 'The settings could not be saved.', 'imagina-player' )
			);

			return false;
		} finally {
			setSaving( false );
		}
	};

	if ( error && ! settings ) {
		return <div className="imgpa imgpa--error">{ error }</div>;
	}

	if ( ! settings ) {
		return (
			<div className="imgpa imgpa--loading">
				<span className="imgpa-spinner" aria-hidden="true" />
				{ __( 'Loading…', 'imagina-player' ) }
			</div>
		);
	}

	return (
		<div className="imgpa">
			<div className="imgpa-header">
				<div className="imgpa-header__brand">
					<span className="imgpa-logo" aria-hidden="true">
						<svg
							viewBox="0 0 24 24"
							width="22"
							height="22"
							fill="none"
							stroke="currentColor"
							strokeWidth="2"
							strokeLinecap="round"
						>
							<path d="M3 12h2M8 6v12M13 9v6M18 4v16M21 11v2" />
						</svg>
					</span>
					<span>
						<strong>
							{ __( 'Imagina Player', 'imagina-player' ) }
						</strong>
						<small>{ settings.system.version }</small>
					</span>
				</div>

				<div className="imgpa-header__actions">
					{ message && (
						<span className="imgpa-saved">{ message }</span>
					) }
					{ error && <span className="imgpa-error">{ error }</span> }
					<button
						type="button"
						className="imgpa-btn imgpa-btn--primary"
						onClick={ () => void save() }
						disabled={ saving || ( ! dirty && ! connectionsDirty ) }
					>
						{ saving
							? __( 'Saving…', 'imagina-player' )
							: __( 'Save changes', 'imagina-player' ) }
					</button>
				</div>
			</div>

			{ adjusted.length > 0 && (
				<ul className="imgpa-adjusted" role="status">
					{ adjusted.map( ( line ) => (
						<li key={ line }>{ line }</li>
					) ) }
				</ul>
			) }

			<div className="imgpa-body">
				<nav
					className="imgpa-nav"
					aria-label={ __( 'Sections', 'imagina-player' ) }
				>
					{ SECTIONS.map( ( item ) => (
						<button
							key={ item.id }
							type="button"
							className={ `imgpa-nav__item${
								section === item.id ? ' is-active' : ''
							}` }
							aria-current={
								section === item.id ? 'page' : undefined
							}
							onClick={ () => setSection( item.id ) }
						>
							{ item.label }
						</button>
					) ) }
				</nav>

				<div className="imgpa-main">
					{ 'presets' === section && (
						<PresetsPanel
							settings={ settings }
							onChange={ ( presets: Record< string, Preset > ) =>
								patch( { presets } )
							}
						/>
					) }
					{ 'branding' === section && (
						<BrandingPanel
							settings={ settings }
							onChange={ patch }
						/>
					) }
					{ 'waveforms' === section && (
						<WaveformsPanel
							settings={ settings }
							onChange={ patch }
						/>
					) }
					{ 'video' === section && (
						<VideoPanel settings={ settings } onChange={ patch } />
					) }
					{ 'metadata' === section && (
						<MetadataPanel
							settings={ settings }
							onChange={ patch }
						/>
					) }
					{ 'protection' === section && (
						<ProtectionPanel
							settings={ settings }
							onChange={ patch }
						/>
					) }
					{ 'stats' === section && (
						<StatsPanel settings={ settings } onChange={ patch } />
					) }
					{ 'leads' === section && (
						<LeadsPanel settings={ settings } onChange={ patch } />
					) }
					{ 'integrations' === section && (
						<>
							<OtherPlayers />
							<IntegrationsPanel
								data={ connections }
								onLoad={ setConnections }
								onChange={ ( changed ) => {
									setConnections( changed );
									setConnectionsDirty( true );
									setMessage( '' );
								} }
								save={ save }
							/>
						</>
					) }
					{ 'advanced' === section && (
						<AdvancedPanel
							settings={ settings }
							onChange={ patch }
						/>
					) }
				</div>
			</div>
		</div>
	);
}
