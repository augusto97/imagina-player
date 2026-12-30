import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { reason } from '../shared/failure';
import { canMeasure } from '../shared/measure';
import { measureTrack } from '../shared/measure-track';
import {
	generateWaveform,
	diagnoseFile,
	listPendingWaveforms,
	runProtectionSelfCheck,
	storeWaveform,
} from './api';
import type { Diagnosis, SelfCheckResult } from './api';
import {
	Card,
	ColorInput,
	ColorOrAuto,
	Field,
	MediaInput,
	Notice,
	NumberInput,
	Select,
	TextArea,
	TextInput,
	Toggle,
} from './controls';
import { PreviewFrame } from './PreviewFrame';
import type { SettingsPayload } from './types';

interface PanelProps {
	settings: SettingsPayload;
	onChange: ( patch: Partial< SettingsPayload > ) => void;
}

/**
 * Why ffmpeg is unavailable, said in terms of what to do about it.
 *
 * One message for three situations was the bug: a host that forbids running
 * any process, a path typed in wrong, and nothing installed all read as
 * "not found", and only the last one is answered by asking the host to
 * install it.
 * @param state
 */
function ffmpegProblem(
	state: SettingsPayload[ 'system' ][ 'ffmpegState' ]
): string {
	switch ( state ) {
		case 'processes-disabled':
			return __(
				'This host does not let PHP start other programs (popen is in disable_functions), so ffmpeg cannot be used even if it is installed.',
				'imagina-player'
			);
		case 'path-missing':
			return __(
				'The ffmpeg path set below does not point at a file that exists on this server.',
				'imagina-player'
			);
		case 'path-not-ffmpeg':
			return __(
				'The ffmpeg path set below was reachable but did not answer as ffmpeg. Check the path, or clear it to search the usual locations.',
				'imagina-player'
			);
		default:
			return __(
				'ffmpeg is not installed on this server. Ask your host to add it, or set its path below if it lives somewhere unusual.',
				'imagina-player'
			);
	}
}

/**
 * The report, as plain text somebody can paste into a message.
 * @param report
 * @param url
 */
function describe( report: Diagnosis, url: string ): string {
	const lines: string[] = [ 'Imagina Player — file check', url, '' ];

	for ( const [ key, value ] of Object.entries( report.environment ) ) {
		lines.push(
			key +
				': ' +
				( 'object' === typeof value
					? JSON.stringify( value )
					: String( value ) )
		);
	}

	lines.push( '' );

	for ( const step of report.steps ) {
		/*
		 * "coped" rather than "ok" or "FAILED": the request really did fail and
		 * the measuring really does work anyway, and calling that either name
		 * on its own is a wrong answer. A red line beside a waveform that works
		 * sends somebody looking for a problem they have already got past.
		 */
		let verdict = step.ok ? 'ok' : 'FAILED';

		if ( step.handled ) {
			verdict = 'coped';
		}

		const bits = [ verdict ];

		for ( const field of [
			'status',
			'seconds',
			'type',
			'length',
			'acceptsRanges',
			'contentRange',
			'bytes',
			'error',
			'handled',
			'detail',
		] as const ) {
			const value = step[ field ];

			if ( undefined !== value && '' !== value ) {
				bits.push( field + '=' + String( value ) );
			}
		}

		lines.push( step.step + ': ' + bits.join( ' ' ) );
	}

	return lines.join( '\n' );
}

export function WaveformsPanel( { settings, onChange }: PanelProps ) {
	/*
	 * How many files have no waveform, asked once when the screen opens.
	 *
	 * It decides whether there is anything to say about ffmpeg at all. Without
	 * it the screen warned about ffmpeg on every visit, in alarm colours, to
	 * sites where every waveform was already measured and nothing was wrong —
	 * telling somebody their server cannot do a thing they are not asking it to
	 * do. Null while the answer has not come back, so nothing flashes up and
	 * disappears.
	 */
	const [ pending, setPending ] = useState< number | null >( null );

	useEffect( () => {
		let cancelled = false;

		listPendingWaveforms()
			.then( ( result ) => {
				if ( ! cancelled ) {
					setPending( result.total ?? result.pending.length );
				}
			} )
			.catch( () => {
				// Asking failed. Say nothing rather than guess at a number.
				if ( ! cancelled ) {
					setPending( 0 );
				}
			} );

		return () => {
			cancelled = true;
		};
	}, [] );

	const [ diagnoseUrl, setDiagnoseUrl ] = useState( '' );
	const [ diagnosing, setDiagnosing ] = useState( false );
	const [ diagnosisText, setDiagnosisText ] = useState( '' );

	const runDiagnosis = async (): Promise< void > => {
		setDiagnosing( true );
		setDiagnosisText( '' );

		try {
			const report = await diagnoseFile( diagnoseUrl.trim() );

			setDiagnosisText( describe( report, diagnoseUrl.trim() ) );
		} catch ( failure ) {
			/*
			 * A failure here is a result too, and the most telling one: this
			 * endpoint only reads and reports, so if it cannot answer then the
			 * request is not reaching PHP at all.
			 */
			setDiagnosisText(
				[
					'Imagina Player — file check',
					diagnoseUrl.trim(),
					'',
					'The check itself could not run: ' +
						( failure instanceof Error
							? failure.message
							: String( failure ) ),
					'',
					'This endpoint only reads and reports, so a failure here means the',
					'request did not reach WordPress — something in front of it (a',
					'firewall, a security plugin, a CDN) is answering instead.',
				].join( '\n' )
			);
		} finally {
			setDiagnosing( false );
		}
	};

	const [ status, setStatus ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	/** What failed and why, listed rather than counted. */
	const [ report, setReport ] = useState<
		Array< { title: string; why: string } >
	>( [] );

	const peaks = settings.peaks;
	const set = ( patch: Partial< SettingsPayload[ 'peaks' ] > ): void =>
		onChange( { peaks: { ...peaks, ...patch } } );

	/**
	 * Sequential, not parallel: each call runs ffmpeg over a whole file, and
	 * twenty at once is how a shared host falls over.
	 */
	/**
	 * Measure one file in this browser and store the result.
	 *
	 * Only reached when the server has no ffmpeg. It downloads the whole file,
	 * which is why progress is reported down to the percent: a ninety-megabyte
	 * recording takes a while, and silence reads as a hang.
	 *
	 * @param item       The pending file.
	 * @param item.id    Its attachment id.
	 * @param item.title Its name, for the progress line.
	 * @param item.url   Where to fetch it from.
	 * @param index      Its place in the run.
	 * @param total      How many there are.
	 */
	const measureHere = async (
		item: { id: number; title: string; url: string },
		index: number,
		total: number
	): Promise< void > => {
		if ( ! item.url ) {
			throw new Error( 'no-url' );
		}

		/*
		 * Through this site's doorway when the file is on another domain, which
		 * this did not do — so a library of tracks played from a media host
		 * failed at the first fetch, every one of them, with a message about
		 * cross-origin refusals. The editor's notice had known how to do this
		 * for some time; there is one copy of it now and both use it.
		 */
		const result = await measureTrack(
			item.url,
			peaks.resolution,
			( progress ) => {
				setStatus(
					sprintf(
						/* translators: 1: current file number, 2: total, 3: file name, 4: what is happening */
						__( '%1$d of %2$d — %3$s — %4$s', 'imagina-player' ),
						index,
						total,
						item.title,
						'decoding' === progress.stage
							? __( 'measuring', 'imagina-player' )
							: sprintf(
									/* translators: %d: percentage downloaded. */
									__( 'downloading %d%%', 'imagina-player' ),
									Math.max(
										0,
										Math.round( progress.ratio * 100 )
									)
							  )
					)
				);
			}
		);

		await storeWaveform( item.id, result.peaks, result.duration, item.url );
	};

	const generateAll = async (): Promise< void > => {
		setBusy( true );
		setReport( [] );
		setStatus(
			__( 'Looking for files without a waveform…', 'imagina-player' )
		);

		try {
			const { pending: waiting } = await listPendingWaveforms();

			// However this run ends, the note above reflects what is left
			// rather than what was there when the screen opened.
			setPending( waiting.length );

			if ( ! waiting.length ) {
				setStatus(
					__( 'Every file already has a waveform.', 'imagina-player' )
				);

				return;
			}

			let done = 0;

			/*
			 * Every failure, with its own reason, rather than a count and the
			 * first message.
			 *
			 * "Nine of twenty generated. The rest failed — the first: ..." is
			 * not something anybody can act on: it does not say which eleven,
			 * and the eleven rarely failed for the same reason. One might be
			 * behind hotlink protection, one might not be audio, one might be a
			 * file the host truncates.
			 */
			const failures: Array< { title: string; why: string } > = [];

			for ( let i = 0; i < waiting.length; i++ ) {
				setStatus(
					sprintf(
						/* translators: 1: current file number, 2: total, 3: file name */
						__( 'Generating %1$d of %2$d: %3$s', 'imagina-player' ),
						i + 1,
						waiting.length,
						waiting[ i ].title
					)
				);

				try {
					if ( settings.system.ffmpeg ) {
						await generateWaveform( waiting[ i ].id );
					} else {
						await measureHere(
							waiting[ i ],
							i + 1,
							waiting.length
						);
					}

					done++;
				} catch ( failure ) {
					// One unreadable file should not stop the rest, but the
					// reason is kept: a count of failures with no cause is a
					// dead end for whoever has to fix it.
					failures.push( {
						title: waiting[ i ].title || waiting[ i ].url,
						// The same sentence the editor shows, rather than the
						// raw tag the measuring code throws.
						why: reason( failure ),
					} );
				}
			}

			setPending( Math.max( 0, waiting.length - done ) );
			setReport( failures );

			setStatus(
				sprintf(
					/* translators: 1: number generated, 2: total */
					__( '%1$d of %2$d generated.', 'imagina-player' ),
					done,
					waiting.length
				)
			);
		} catch {
			setStatus(
				__(
					'The list of pending files could not be loaded.',
					'imagina-player'
				)
			);
		} finally {
			setBusy( false );
		}
	};

	return (
		<>
			{ /*
			     Facts from this server about one file, because everything the
			     browser can see is that a request failed. Whether the file's
			     own host refused us, whether something in front of WordPress
			     refused the request before PHP saw it, what PHP is actually
			     allowed to do — none of that is visible from outside, and
			     without it the only thing left is guessing.
			*/ }
			<Card
				title={ __( 'Why a file will not measure', 'imagina-player' ) }
				description={ __(
					'Paste the address of a track that has no waveform. This asks the server what happens when it goes for it, and reports what it finds.',
					'imagina-player'
				) }
			>
				<Field label={ __( 'File address', 'imagina-player' ) }>
					<TextInput
						value={ diagnoseUrl }
						onChange={ setDiagnoseUrl }
						placeholder="https://…/track.mp3"
						mono
					/>
				</Field>

				<button
					type="button"
					className="imgpa-btn imgpa-btn--primary"
					onClick={ runDiagnosis }
					disabled={ diagnosing || '' === diagnoseUrl.trim() }
				>
					{ diagnosing
						? __( 'Checking…', 'imagina-player' )
						: __( 'Check this file', 'imagina-player' ) }
				</button>

				{ '' !== diagnosisText && (
					<>
						<p className="imgpa-hint">
							{ __(
								'Select all of this and send it to whoever is helping you — it is the whole answer.',
								'imagina-player'
							) }
						</p>
						<textarea
							className="imgpa-report"
							aria-label={ __(
								'What was found about this file',
								'imagina-player'
							) }
							readOnly
							rows={ 14 }
							value={ diagnosisText }
							onFocus={ ( event ) => event.target.select() }
						/>
					</>
				) }
			</Card>

			<Card
				title={ __( 'Waveforms', 'imagina-player' ) }
				description={ __(
					'How the shape of each track is measured and stored.',
					'imagina-player'
				) }
			>
				{ settings.system.ffmpeg && (
					<Notice tone="good">
						{ __(
							'ffmpeg was found on this server, so waveforms are generated here.',
							'imagina-player'
						) }
						{ settings.system.ffmpegBinary && (
							<code> { settings.system.ffmpegBinary }</code>
						) }
					</Notice>
				) }

				{ /*
				     Only when there is something to do about it.

				     This was an alarm on every visit to any site without
				     ffmpeg, whether or not anything was missing a waveform —
				     red, bold, and about a server capability the site is not
				     using. On a site where every track is already measured
				     there is nothing wrong and nothing to act on, and a warning
				     that cannot be acted on only makes people think their site
				     is broken.

				     So: nothing at all when every file has a waveform, and when
				     some do not, a plain note about what to press rather than a
				     complaint about the server. The technical reason moves to
				     the ffmpeg field below, where somebody who wants it will
				     look.
				*/ }
				{ ! settings.system.ffmpeg &&
					null !== pending &&
					pending > 0 && (
						<Notice tone="info">
							<strong>
								{ sprintf(
									/* translators: %d: how many files have no waveform. */
									_n(
										'%d file in your library has no waveform yet.',
										'%d files in your library have no waveform yet.',
										pending,
										'imagina-player'
									),
									pending
								) }
							</strong>{ ' ' }
							{ __(
								'This server cannot measure them, so measure them here: “Generate missing waveforms” below downloads each file once, in this browser, and stores the result for every visitor.',
								'imagina-player'
							) }
						</Notice>
					) }

				<Field
					label={ __( 'Bars per waveform', 'imagina-player' ) }
					help={ __(
						'How many amplitude samples are stored per track. 400 suits players up to about 1200px wide.',
						'imagina-player'
					) }
				>
					<NumberInput
						value={ peaks.resolution }
						min={ 32 }
						max={ 2000 }
						onChange={ ( resolution ) => set( { resolution } ) }
					/>
				</Field>

				<Field
					label={ __( 'ffmpeg path', 'imagina-player' ) }
					/*
					 * Where the reason lives now.
					 *
					 * As a banner it was an alarm about something the site is
					 * not using; as the help text under the field it is the
					 * answer to the question somebody is asking at the moment
					 * they ask it — "why is this field not doing anything?"
					 */
					help={
						settings.system.ffmpeg
							? __(
									'Leave empty to search the usual locations.',
									'imagina-player'
							  )
							: ffmpegProblem( settings.system.ffmpegState ) +
							  ' ' +
							  __(
									'Waveforms are measured in the browser instead, which works for any length of file and costs your visitors nothing.',
									'imagina-player'
							  )
					}
				>
					<TextInput
						value={ peaks.ffmpeg_path }
						mono
						placeholder="/usr/bin/ffmpeg"
						onChange={ ( value ) => set( { ffmpeg_path: value } ) }
					/>
				</Field>

				<div className="imgpa-toggles">
					<Toggle
						label={ __(
							'Generate on the server',
							'imagina-player'
						) }
						help={ __(
							'Runs outside the page request, so nobody waits for it.',
							'imagina-player'
						) }
						checked={ peaks.server_generation }
						onChange={ ( value ) =>
							set( { server_generation: value } )
						}
					/>
					<Toggle
						label={ __(
							'Let the browser fill in the gaps',
							'imagina-player'
						) }
						help={ __(
							'The first visitor analyses a missing waveform and the site stores it. Short files only.',
							'imagina-player'
						) }
						checked={ peaks.client_fallback }
						onChange={ ( value ) =>
							set( { client_fallback: value } )
						}
					/>
				</div>

				<Field
					label={ __( 'Browser size limit', 'imagina-player' ) }
					help={ __(
						'Larger files are never analysed in the browser: decoding expands audio to raw samples in memory, and an hour of stereo is well over a gigabyte.',
						'imagina-player'
					) }
				>
					<NumberInput
						value={ peaks.max_client_mb }
						min={ 1 }
						max={ 200 }
						suffix="MB"
						onChange={ ( value ) =>
							set( { max_client_mb: value } )
						}
					/>
				</Field>
			</Card>

			<Card
				title={ __( 'Generate now', 'imagina-player' ) }
				description={ __(
					'Builds waveforms for every audio and video file that does not have one yet, without waiting for scheduled tasks.',
					'imagina-player'
				) }
			>
				<div className="imgpa-row">
					<button
						type="button"
						className="imgpa-btn"
						disabled={
							busy ||
							( ! settings.system.ffmpeg && ! canMeasure() )
						}
						onClick={ generateAll }
					>
						{ busy
							? __( 'Working…', 'imagina-player' )
							: __(
									'Generate missing waveforms',
									'imagina-player'
							  ) }
					</button>
					<span
						className="imgpa-hint"
						role="status"
						aria-live="polite"
					>
						{ status }
					</span>
				</div>

				{ /*
				     Which ones failed, and why each one did.
				
				     The line above used to be the whole report: a count, and
				     the first failure's message. That says neither which files
				     were left nor what to do about them, and eleven failures
				     rarely share one cause — one file behind hotlink
				     protection, one that is not audio, one on a host that cuts
				     transfers short are three different jobs.
				*/ }
				{ report.length > 0 && (
					<div className="imgpa-failures">
						<p>
							<strong>
								{ sprintf(
									/* translators: %d: how many files could not be measured. */
									_n(
										'%d file could not be measured:',
										'%d files could not be measured:',
										report.length,
										'imagina-player'
									),
									report.length
								) }
							</strong>
						</p>

						<ul>
							{ report.map( ( failure ) => (
								<li key={ failure.title }>
									<strong>{ failure.title }</strong>
									<br />
									{ failure.why }
								</li>
							) ) }
						</ul>
					</div>
				) }
			</Card>
		</>
	);
}

export function ProtectionPanel( { settings, onChange }: PanelProps ) {
	const protection = settings.protection;
	const set = ( patch: Partial< SettingsPayload[ 'protection' ] > ): void =>
		onChange( { protection: { ...protection, ...patch } } );

	const hour = 3600;

	return (
		<>
			<Card
				title={ __( 'Protected media', 'imagina-player' ) }
				description={ __(
					'Files you mark as protected move out of the public uploads folder and are served through a signed link that expires. Mark a file on its own screen in the media library.',
					'imagina-player'
				) }
			>
				<Notice tone="info">
					{ __(
						'This stops the file URL being copied, shared or hotlinked, and can require a login or a membership check. It cannot stop someone who is allowed to listen from recording what they hear — nothing short of DRM can.',
						'imagina-player'
					) }
				</Notice>

				<div className="imgpa-toggles">
					<Toggle
						label={ __(
							'Serve protected files through signed links',
							'imagina-player'
						) }
						checked={ protection.enabled }
						onChange={ ( enabled ) => set( { enabled } ) }
					/>
				</div>

				<Field
					label={ __( 'Link lifetime', 'imagina-player' ) }
					help={ __(
						'A shared link stops working after this. Players ask for a fresh one automatically, so page caching stays safe.',
						'imagina-player'
					) }
				>
					<Select
						value={ String( protection.ttl ) }
						onChange={ ( ttl ) => set( { ttl: Number( ttl ) } ) }
						options={ [
							{
								value: String( hour ),
								label: __( '1 hour', 'imagina-player' ),
							},
							{
								value: String( 6 * hour ),
								label: __( '6 hours', 'imagina-player' ),
							},
							{
								value: String( 12 * hour ),
								label: __( '12 hours', 'imagina-player' ),
							},
							{
								value: String( 24 * hour ),
								label: __( '24 hours', 'imagina-player' ),
							},
							{
								value: String( 168 * hour ),
								label: __( '7 days', 'imagina-player' ),
							},
						] }
					/>
				</Field>

				<div className="imgpa-toggles">
					<Toggle
						label={ __(
							'Require a logged-in user',
							'imagina-player'
						) }
						checked={ protection.require_login }
						onChange={ ( value ) =>
							set( { require_login: value } )
						}
					/>
					<Toggle
						label={ __(
							'Tie each link to the user it was issued to',
							'imagina-player'
						) }
						checked={ protection.bind_to_user }
						onChange={ ( value ) => set( { bind_to_user: value } ) }
					/>
					<Toggle
						label={ __(
							'Tie each link to the visitor’s network',
							'imagina-player'
						) }
						help={ __(
							'Adds a barrier to forwarding, but a listener moving from Wi-Fi to mobile needs a fresh link.',
							'imagina-player'
						) }
						checked={ protection.bind_to_ip }
						onChange={ ( value ) => set( { bind_to_ip: value } ) }
					/>
				</div>
			</Card>

			<Card
				title={ __( 'Delivery', 'imagina-player' ) }
				description={ __(
					'Streaming through PHP keeps a worker busy for the whole playback. On a site with long tracks, hand the transfer to the web server.',
					'imagina-player'
				) }
			>
				<Field label={ __( 'Method', 'imagina-player' ) }>
					<Select
						value={ protection.delivery }
						onChange={ ( delivery ) => set( { delivery } ) }
						options={ [
							{
								value: 'php',
								label: __(
									'PHP (works everywhere)',
									'imagina-player'
								),
							},
							{
								value: 'xaccel',
								label: __(
									'X-Accel-Redirect (nginx)',
									'imagina-player'
								),
							},
							{
								value: 'xsendfile',
								label: __(
									'X-Sendfile (Apache/LiteSpeed)',
									'imagina-player'
								),
							},
						] }
					/>
				</Field>

				<Field label={ __( 'X-Accel location', 'imagina-player' ) }>
					<TextInput
						value={ protection.xaccel_prefix }
						mono
						onChange={ ( value ) =>
							set( { xaccel_prefix: value } )
						}
					/>
				</Field>

				<Field
					label={ __( 'Protected files live in', 'imagina-player' ) }
					wide
				>
					<code className="imgpa-code">
						{ settings.system.vaultDir }
					</code>
				</Field>

				{ settings.system.htaccess ? (
					<Notice tone="good">
						{ __(
							'This server reads .htaccess, and the plugin writes deny rules into that folder. Nothing else to do.',
							'imagina-player'
						) }
					</Notice>
				) : (
					<Notice tone="warn">
						<p>
							{ __(
								'This server does not appear to read .htaccess. The folder name is unguessable, but add this to your server configuration so the files cannot be reached directly at all:',
								'imagina-player'
							) }
						</p>
						<pre className="imgpa-pre">
							{ `location ^~ /wp-content/uploads/${ settings.system.vaultName }/ {\n\tinternal;\n}` }
							{ 'xaccel' === protection.delivery &&
								`\n\nlocation ${ protection.xaccel_prefix } {\n\tinternal;\n\talias ${ settings.system.vaultDir }/;\n}` }
						</pre>
					</Notice>
				) }
			</Card>

			<SelfCheckCard />
		</>
	);
}

/**
 * Does the protection actually protect?
 *
 * Everything above is a statement of intent. Whether the web server enforces it
 * is a separate question with a well-known wrong answer — nginx never reads the
 * .htaccess the plugin writes — so this asks the server instead of asking the
 * settings. It drops a decoy file in the vault, fetches it over real HTTP with
 * no cookies, and reports the status line.
 */
function SelfCheckCard() {
	const [ result, setResult ] = useState< SelfCheckResult | null >( null );
	const [ running, setRunning ] = useState( false );
	const [ error, setError ] = useState( '' );

	const run = async (): Promise< void > => {
		setRunning( true );
		setError( '' );

		try {
			setResult( await runProtectionSelfCheck() );
		} catch ( failure ) {
			setResult( null );
			setError(
				failure instanceof Error
					? failure.message
					: __( 'The check could not be run.', 'imagina-player' )
			);
		} finally {
			setRunning( false );
		}
	};

	const tone = ( status: SelfCheckResult[ 'status' ] ): 'good' | 'warn' =>
		'pass' === status ? 'good' : 'warn';

	return (
		<Card
			title={ __( 'Check that it works', 'imagina-player' ) }
			description={ __(
				'Tries to reach a protected file the way a stranger would: a real request to this site, from this site, carrying no login. What comes back is what any visitor would get.',
				'imagina-player'
			) }
		>
			<div className="imgpa-row">
				<button
					type="button"
					className="imgpa-btn imgpa-btn--primary"
					onClick={ run }
					disabled={ running }
				>
					{ running
						? __( 'Checking…', 'imagina-player' )
						: __( 'Run the check', 'imagina-player' ) }
				</button>
				{ result && (
					<span className="imgpa-hint">{ result.summary }</span>
				) }
			</div>

			{ '' !== error && <Notice tone="warn">{ error }</Notice> }

			{ result && (
				<>
					<Notice tone={ tone( result.status ) }>
						{ result.summary }
					</Notice>

					<ul className="imgpa-checks">
						{ result.checks.map( ( check ) => (
							<li
								key={ check.id }
								className={ `imgpa-check imgpa-check--${ check.status }` }
							>
								<span
									className="imgpa-check__mark"
									aria-hidden="true"
								>
									{ MARKS[ check.status ] }
								</span>
								<span className="imgpa-check__text">
									<strong>{ check.label }</strong>
									<span className="imgpa-sr">
										{ STATUS_LABELS[ check.status ]() }
									</span>
									{ '' !== check.detail && (
										<span className="imgpa-check__detail">
											{ check.detail }
										</span>
									) }
								</span>
							</li>
						) ) }
					</ul>
				</>
			) }
		</Card>
	);
}

const MARKS: Record< SelfCheckResult[ 'status' ], string > = {
	pass: '✓',
	fail: '✕',
	warn: '!',
	skip: '–',
};

/* Read out by a screen reader, which cannot see the colour or the glyph. */
const STATUS_LABELS: Record< SelfCheckResult[ 'status' ], () => string > = {
	pass: () => __( 'Passed.', 'imagina-player' ),
	fail: () => __( 'Failed.', 'imagina-player' ),
	warn: () => __( 'Needs attention.', 'imagina-player' ),
	skip: () => __( 'Not checked.', 'imagina-player' ),
};

/**
 * Where a track's name comes from when a block does not say.
 *
 * All of this already happened and none of it could be seen or changed: an
 * author saw two empty fields and no reason to believe anything would fill
 * them, which is indistinguishable from the feature not existing.
 * @param root0
 * @param root0.settings
 * @param root0.onChange
 */
export function MetadataPanel( { settings, onChange }: PanelProps ) {
	const metadata = settings.metadata;
	const set = ( patch: Partial< SettingsPayload[ 'metadata' ] > ): void =>
		onChange( { metadata: { ...metadata, ...patch } } );

	return (
		<>
			<Card
				title={ __( 'Track details', 'imagina-player' ) }
				description={ __(
					'What a player shows when you leave the title or the artist empty in the block. Anything you type in the block always wins.',
					'imagina-player'
				) }
			>
				<Field
					label={ __( 'Title', 'imagina-player' ) }
					help={ __(
						'Everything tries the file’s own tags first, then what the file is called in your library, then the file name itself.',
						'imagina-player'
					) }
				>
					<Select
						value={ metadata.title_from }
						onChange={ ( value ) => set( { title_from: value } ) }
						options={ [
							{
								value: 'auto',
								label: __(
									'Whatever is there, in that order',
									'imagina-player'
								),
							},
							{
								value: 'tags',
								label: __(
									'Only the file’s tags',
									'imagina-player'
								),
							},
							{
								value: 'post',
								label: __(
									'Only the media library title',
									'imagina-player'
								),
							},
							{
								value: 'file',
								label: __(
									'Only the file name',
									'imagina-player'
								),
							},
							{
								value: 'none',
								label: __( 'Leave it empty', 'imagina-player' ),
							},
						] }
					/>
				</Field>

				<Field label={ __( 'Artist', 'imagina-player' ) }>
					<Select
						value={ metadata.artist_from }
						onChange={ ( value ) => set( { artist_from: value } ) }
						options={ [
							{
								value: 'auto',
								label: __(
									'From the file’s tags',
									'imagina-player'
								),
							},
							{
								value: 'none',
								label: __( 'Leave it empty', 'imagina-player' ),
							},
						] }
					/>
				</Field>

				<div className="imgpa-toggles">
					<Toggle
						label={ __(
							'Fall back to the file name',
							'imagina-player'
						) }
						help={ __(
							'“2024–03–11_mi-conferencia_01.mp3” becomes “Mi conferencia 01”. It is the only thing a track pasted from a streaming provider has, since there are no tags to read.',
							'imagina-player'
						) }
						checked={ metadata.from_filename }
						onChange={ ( value ) =>
							set( { from_filename: value } )
						}
					/>
					<Toggle
						label={ __(
							'Use the cover art inside the file',
							'imagina-player'
						) }
						help={ __(
							'Audio files often carry their own artwork, and WordPress pulls it out when you upload.',
							'imagina-player'
						) }
						checked={ metadata.use_cover }
						onChange={ ( value ) => set( { use_cover: value } ) }
					/>
				</div>
			</Card>
		</>
	);
}

/**
 * How every video behaves, unless a block says otherwise.
 *
 * These were hardcoded in the renderer until 1.9.0. That is worth saying out
 * loud: the video player worked, and none of it could be changed, which from
 * the outside is indistinguishable from the feature not being finished.
 * @param root0
 * @param root0.settings
 * @param root0.onChange
 */
export function VideoPanel( { settings, onChange }: PanelProps ) {
	const video = settings.video;
	const set = ( patch: Partial< SettingsPayload[ 'video' ] > ): void =>
		onChange( { video: { ...video, ...patch } } );

	return (
		<>
			{ /*
			     The preset editor has had a live preview since the beginning
			     and this screen had none, so every video setting was a guess
			     followed by publishing a post to look at it. It is the same
			     frame, the same renderer, and it takes the settings as they
			     are on screen rather than as they were last saved.
			*/ }
			<Card
				title={ __( 'Preview', 'imagina-player' ) }
				description={ __(
					'The default preset, drawn as a video, with the settings below as they stand now.',
					'imagina-player'
				) }
			>
				<PreviewFrame
					preset={
						/*
						 * Named, not "whichever came first": a site that has
						 * renamed or reordered its presets would otherwise get
						 * a preview of a different one than a block with no
						 * preset chosen actually uses.
						 */
						settings.presets.default ??
						settings.presets[ Object.keys( settings.presets )[ 0 ] ]
					}
					medium="video"
					video={ video as unknown as Record< string, unknown > }
				/>
			</Card>

			<Card
				title={ __( 'The picture', 'imagina-player' ) }
				description={ __(
					'How a video is shaped and what shows before it plays.',
					'imagina-player'
				) }
			>
				<Field
					label={ __( 'Shape', 'imagina-player' ) }
					help={ __(
						'What a block uses when you have not chosen one. The box holds this shape before the video loads, so the page does not jump.',
						'imagina-player'
					) }
				>
					<Select
						value={ video.ratio }
						onChange={ ( value ) => set( { ratio: value } ) }
						options={ [
							{
								value: '16:9',
								label: __(
									'Widescreen (16:9)',
									'imagina-player'
								),
							},
							{
								value: '4:3',
								label: __( 'Classic (4:3)', 'imagina-player' ),
							},
							{
								value: '1:1',
								label: __( 'Square (1:1)', 'imagina-player' ),
							},
							{
								value: '9:16',
								label: __(
									'Vertical (9:16)',
									'imagina-player'
								),
							},
						] }
					/>
				</Field>

				<Field
					label={ __( 'Poster', 'imagina-player' ) }
					help={ __(
						'Crop to fill cuts the edges to fill the box. Show all of it shows the whole image and lets the black show through.',
						'imagina-player'
					) }
				>
					<Select
						value={ video.poster_fit }
						onChange={ ( value ) => set( { poster_fit: value } ) }
						options={ [
							{
								value: 'cover',
								label: __( 'Crop to fill', 'imagina-player' ),
							},
							{
								value: 'contain',
								label: __( 'Show all of it', 'imagina-player' ),
							},
						] }
					/>
				</Field>

				<div className="imgpa-toggles">
					<Toggle
						label={ __(
							'Big play button over the picture',
							'imagina-player'
						) }
						help={ __(
							'Turn off for a bare picture with only the control bar.',
							'imagina-player'
						) }
						checked={ video.big_play }
						onChange={ ( value ) => set( { big_play: value } ) }
					/>
				</div>
			</Card>

			<Card
				title={ __( 'Controls', 'imagina-player' ) }
				description={ __(
					'What appears on the bar over the video, and how long it stays. On a phone the bar keeps play, the time, sound, subtitles, the gear and full screen, and offers the rest in the gear.',
					'imagina-player'
				) }
			>
				<Field
					label={ __( 'Hide the controls after', 'imagina-player' ) }
					help={ __(
						'Seconds of stillness while playing. Zero keeps them up for good, which suits a lesson more than a film.',
						'imagina-player'
					) }
				>
					<NumberInput
						value={ Math.round( video.hide_after / 100 ) / 10 }
						min={ 0 }
						max={ 20 }
						step={ 0.5 }
						suffix="s"
						onChange={ ( value ) =>
							set( { hide_after: Math.round( value * 1000 ) } )
						}
					/>
				</Field>

				<div className="imgpa-toggles">
					<Toggle
						label={ __( 'Title and artist', 'imagina-player' ) }
						checked={ Boolean( video.show_title ) }
						onChange={ ( value ) => set( { show_title: value } ) }
					/>
					<Toggle
						label={ __(
							'Elapsed and total time',
							'imagina-player'
						) }
						checked={ Boolean( video.show_time ) }
						onChange={ ( value ) => set( { show_time: value } ) }
					/>
					<Toggle
						label={ __(
							'Skip back and forward',
							'imagina-player'
						) }
						checked={ Boolean( video.show_skip ) }
						onChange={ ( value ) => set( { show_skip: value } ) }
					/>
					<Toggle
						label={ __( 'Volume', 'imagina-player' ) }
						checked={ Boolean( video.show_volume ) }
						onChange={ ( value ) => set( { show_volume: value } ) }
					/>
					<Toggle
						label={ __( 'Playback speed', 'imagina-player' ) }
						checked={ video.show_speed }
						onChange={ ( value ) => set( { show_speed: value } ) }
					/>
					<Toggle
						label={ __( 'Subtitles button', 'imagina-player' ) }
						help={ __(
							'Only appears on a video that actually carries subtitles.',
							'imagina-player'
						) }
						checked={ Boolean( video.show_captions ) }
						onChange={ ( value ) =>
							set( { show_captions: value } )
						}
					/>
					<Toggle
						label={ __( 'Chapters button', 'imagina-player' ) }
						checked={ Boolean( video.show_chapters ) }
						onChange={ ( value ) =>
							set( { show_chapters: value } )
						}
					/>
					<Toggle
						label={ __( 'Search what is said', 'imagina-player' ) }
						help={ __(
							'A box that finds the moment a word is spoken and jumps to it. Uses the subtitles the video already carries, so there is nothing to index and nothing extra to download.',
							'imagina-player'
						) }
						checked={ Boolean( video.show_search ) }
						onChange={ ( value ) => set( { show_search: value } ) }
					/>
					<Toggle
						label={ __(
							'Transcript under the picture',
							'imagina-player'
						) }
						help={ __(
							'The whole of what is said, as a list under the video that follows playback and can be searched. Built from the subtitles the video already carries.',
							'imagina-player'
						) }
						checked={ Boolean( video.show_transcript ) }
						onChange={ ( value ) =>
							set( { show_transcript: value } )
						}
					/>
					<Toggle
						label={ __( 'Full screen', 'imagina-player' ) }
						checked={ video.show_fullscreen }
						onChange={ ( value ) =>
							set( { show_fullscreen: value } )
						}
					/>
					<Toggle
						label={ __( 'Picture in picture', 'imagina-player' ) }
						help={ __(
							'The button only appears where the browser supports it.',
							'imagina-player'
						) }
						checked={ video.show_pip }
						onChange={ ( value ) => set( { show_pip: value } ) }
					/>
					<Toggle
						label={ __( 'Play on a TV', 'imagina-player' ) }
						help={ __(
							'AirPlay and Chromecast. The button only appears when there is a TV or a speaker nearby to send it to, and never on a protected file.',
							'imagina-player'
						) }
						checked={ video.show_cast }
						onChange={ ( value ) => set( { show_cast: value } ) }
					/>
				</div>
			</Card>

			<Card
				title={ __( 'Behaviour', 'imagina-player' ) }
				description={ __(
					'How a video behaves, rather than what it shows.',
					'imagina-player'
				) }
			>
				<div className="imgpa-toggles">
					<Toggle
						label={ __(
							'Subtitles on from the start',
							'imagina-player'
						) }
						help={ __(
							'For an audience that mostly watches with the sound off. A viewer who turns them off is remembered, and this does not override that.',
							'imagina-player'
						) }
						checked={ Boolean( video.captions_on ) }
						onChange={ ( value ) => set( { captions_on: value } ) }
					/>
					<Toggle
						label={ __(
							'Stop when it leaves the screen',
							'imagina-player'
						) }
						help={ __(
							'Pauses when the tab goes to the background or the picture scrolls away. It does not start again by itself.',
							'imagina-player'
						) }
						checked={ Boolean( video.focus_mode ) }
						onChange={ ( value ) => set( { focus_mode: value } ) }
					/>
				</div>
			</Card>

			<Card
				title={ __( 'Keeping the file', 'imagina-player' ) }
				description={ __(
					'What stops a visitor walking off with the video itself.',
					'imagina-player'
				) }
			>
				<Field
					label={ __(
						'Viewer’s name over the picture',
						'imagina-player'
					) }
					help={ __(
						'For paid lessons. Shown only to somebody signed in, and only their own name or email, moving every few seconds, so a screen recording carries the name of whoever made it. Picture-in-picture is turned off with it. Each block can say otherwise.',
						'imagina-player'
					) }
				>
					<Select
						value={ video.viewer_mark ?? 'off' }
						onChange={ ( value ) => set( { viewer_mark: value } ) }
						options={ [
							{
								value: 'off',
								label: __( 'Off', 'imagina-player' ),
							},
							{
								value: 'name',
								label: __( 'Their name', 'imagina-player' ),
							},
							{
								value: 'email',
								label: __( 'Their email', 'imagina-player' ),
							},
							{
								value: 'both',
								label: __(
									'Their name and email',
									'imagina-player'
								),
							},
						] }
					/>
				</Field>

				{ 'off' !== ( video.viewer_mark ?? 'off' ) && (
					<Field
						label={ __( 'How faint', 'imagina-player' ) }
						help={ __(
							'Opacity of the name. Faint enough not to spoil the picture, strong enough to survive a recording.',
							'imagina-player'
						) }
					>
						<NumberInput
							value={ video.viewer_mark_opacity ?? 30 }
							min={ 10 }
							max={ 80 }
							step={ 5 }
							suffix="%"
							onChange={ ( value ) =>
								set( { viewer_mark_opacity: value } )
							}
						/>
					</Field>
				) }

				<div className="imgpa-toggles">
					<Toggle
						label={ __(
							'Take away the browser download button',
							'imagina-player'
						) }
						help={ __(
							'Also removes “Save video as”. It has no effect on a player that deliberately offers a download.',
							'imagina-player'
						) }
						checked={ video.block_download }
						onChange={ ( value ) =>
							set( { block_download: value } )
						}
					/>
				</div>

				<Notice tone="info">
					{ __(
						'None of this stops a screen recorder, and neither does DRM. What protects the file is that it lives outside the public folder and its link expires — see Protection.',
						'imagina-player'
					) }
				</Notice>
			</Card>

			<Card
				title={ __( 'Colours and subtitles', 'imagina-player' ) }
				description={ __(
					'How the bar over the picture and the subtitles are painted. Every block can answer differently; this is what one that says nothing uses.',
					'imagina-player'
				) }
			>
				<Field label={ __( 'Control bar', 'imagina-player' ) }>
					<ColorInput
						value={ String( video.chrome_color ?? '#000000' ) }
						onChange={ ( value: string ) =>
							set( { chrome_color: value } )
						}
					/>
				</Field>

				<Field
					label={ __( 'Buttons and times', 'imagina-player' ) }
					help={ __(
						'The icons and the clock on the bar, the rail of the seek bar, and the volume slider’s groove.',
						'imagina-player'
					) }
				>
					<ColorOrAuto
						value={ String( video.control_color ?? 'auto' ) }
						onChange={ ( value: string ) =>
							set( { control_color: value } )
						}
						fallback="#ffffff"
						autoLabel={ __(
							'Whichever of black or white reads on the control bar.',
							'imagina-player'
						) }
					/>
				</Field>

				<Field
					label={ __( 'Played portion', 'imagina-player' ) }
					help={ __(
						'The filled part of the seek bar as the video plays, and the volume knob beside it.',
						'imagina-player'
					) }
				>
					<ColorOrAuto
						value={ String( video.progress_color ?? 'auto' ) }
						onChange={ ( value: string ) =>
							set( { progress_color: value } )
						}
						fallback="#1f2937"
						autoLabel={ __(
							'The preset’s accent colour.',
							'imagina-player'
						) }
					/>
				</Field>

				<Field label={ __( 'Subtitles', 'imagina-player' ) }>
					<ColorInput
						value={ String( video.caption_color ?? '#ffffff' ) }
						onChange={ ( value: string ) =>
							set( { caption_color: value } )
						}
					/>
				</Field>

				<Field label={ __( 'Subtitle size', 'imagina-player' ) }>
					<Select
						value={ String( video.caption_size ?? 'medium' ) }
						onChange={ ( value ) => set( { caption_size: value } ) }
						options={ [
							{
								value: 'small',
								label: __( 'Small', 'imagina-player' ),
							},
							{
								value: 'medium',
								label: __( 'Medium', 'imagina-player' ),
							},
							{
								value: 'large',
								label: __( 'Large', 'imagina-player' ),
							},
							{
								value: 'xlarge',
								label: __( 'Very large', 'imagina-player' ),
							},
						] }
					/>
				</Field>

				<Field
					label={ __( 'Behind the subtitles', 'imagina-player' ) }
					help={ __(
						'A solid band reads over any footage. A shadow is lighter but struggles over a bright, busy shot.',
						'imagina-player'
					) }
				>
					<Select
						value={ String( video.caption_bg ?? 'solid' ) }
						onChange={ ( value ) => set( { caption_bg: value } ) }
						options={ [
							{
								value: 'solid',
								label: __( 'Solid band', 'imagina-player' ),
							},
							{
								value: 'shadow',
								label: __( 'Shadow only', 'imagina-player' ),
							},
							{
								value: 'none',
								label: __( 'Nothing', 'imagina-player' ),
							},
						] }
					/>
				</Field>
			</Card>

			<Card
				title={ __( 'Search engines', 'imagina-player' ) }
				description={ __(
					'What Google and the others are told of a page that has a video.',
					'imagina-player'
				) }
			>
				<Toggle
					label={ __(
						'Tell search engines about the videos',
						'imagina-player'
					) }
					help={ __(
						'With its picture, its length and its chapters, so that a result can show the video and go straight to a moment. Never for a video behind a rule. Turn it off if your SEO plugin already does it.',
						'imagina-player'
					) }
					checked={ Boolean( video.schema ) }
					onChange={ ( value ) => set( { schema: value } ) }
				/>
			</Card>

			<Card
				title={ __( 'YouTube and Vimeo', 'imagina-player' ) }
				description={ __(
					'Paste the address of a video into a Video block and it plays here, with your own controls and your own calls to action.',
					'imagina-player'
				) }
			>
				<div className="imgpa-toggles">
					<Toggle
						label={ __(
							'Use YouTube’s no-cookie domain',
							'imagina-player'
						) }
						help={ __(
							'Loads the video from youtube-nocookie.com, which sets nothing until a visitor presses play. Turn this off only if you need YouTube’s own analytics for these videos.',
							'imagina-player'
						) }
						checked={ Boolean( video.provider_privacy ) }
						onChange={ ( value ) =>
							set( { provider_privacy: value } )
						}
					/>

					<Toggle
						label={ __(
							'Hide YouTube’s own interface',
							'imagina-player'
						) }
						help={ __(
							'A video hosted on YouTube looks like every other video on your site: no title bar, no channel avatar, no “Watch on YouTube” button, and no grid of other videos at the end taking people off your page. Worth knowing: YouTube’s terms for the embedded player ask that it is not obscured, so this is your decision to make rather than one taken for you.',
							'imagina-player'
						) }
						checked={ Boolean( video.provider_bare ) }
						onChange={ ( value ) =>
							set( { provider_bare: value } )
						}
					/>
				</div>

				<Notice tone="info">
					{ __(
						'The YouTube or Vimeo player is not loaded until somebody presses play, so a video nobody watches costs your visitors next to nothing. The picture shown before that comes from YouTube or Vimeo too, unless you choose a cover image of your own: then nothing at all is requested from them until play. These videos are not files on your site, so the protection above does not apply to them.',
						'imagina-player'
					) }
				</Notice>
			</Card>
		</>
	);
}

/**
 * Site-wide brand defaults.
 *
 * These do not restyle existing presets — that would silently rewrite work
 * somebody already did. They are what a *new* preset starts from, plus the logo
 * every player carries.
 * @param root0
 * @param root0.settings
 * @param root0.onChange
 */
export function BrandingPanel( { settings, onChange }: PanelProps ) {
	const branding = settings.branding;
	const set = ( patch: Partial< SettingsPayload[ 'branding' ] > ): void =>
		onChange( { branding: { ...branding, ...patch } } );

	return (
		<>
			<Card
				title={ __( 'Brand colours', 'imagina-player' ) }
				description={ __(
					'What a new preset starts from. Existing presets keep the colours you already gave them.',
					'imagina-player'
				) }
			>
				<Field
					label={ __( 'Accent', 'imagina-player' ) }
					help={ __(
						'Play button and highlights.',
						'imagina-player'
					) }
				>
					<ColorInput
						value={ branding.accent }
						onChange={ ( accent ) => set( { accent } ) }
					/>
				</Field>
				<Field label={ __( 'Waveform', 'imagina-player' ) }>
					<ColorInput
						value={ branding.wave_color }
						onChange={ ( value ) => set( { wave_color: value } ) }
					/>
				</Field>
				<Field label={ __( 'Title', 'imagina-player' ) }>
					<ColorInput
						value={ branding.text_color }
						onChange={ ( value ) => set( { text_color: value } ) }
					/>
				</Field>
				<Field label={ __( 'Artist', 'imagina-player' ) }>
					<ColorInput
						value={ branding.meta_color }
						onChange={ ( value ) => set( { meta_color: value } ) }
					/>
				</Field>
				<Field
					label={ __( 'Buttons', 'imagina-player' ) }
					help={ __(
						'Mute, skip, speed and download, and the rail the volume slider runs along.',
						'imagina-player'
					) }
				>
					<ColorInput
						value={ branding.control_color }
						onChange={ ( value ) =>
							set( { control_color: value } )
						}
					/>
				</Field>
			</Card>

			<Card
				title={ __( 'Logo', 'imagina-player' ) }
				description={ __(
					'Shown at the end of the control row on every player. Leave empty for none.',
					'imagina-player'
				) }
			>
				<Field label={ __( 'Image', 'imagina-player' ) } wide>
					<MediaInput
						value={ branding.logo }
						placeholder="https://…/logo.svg"
						title={ __( 'Choose a logo', 'imagina-player' ) }
						onChange={ ( logo ) => set( { logo } ) }
					/>
				</Field>
				<Field label={ __( 'Links to', 'imagina-player' ) } wide>
					<TextInput
						value={ branding.logo_link }
						mono
						placeholder="https://…"
						onChange={ ( value ) => set( { logo_link: value } ) }
					/>
				</Field>
				<Field label={ __( 'Height', 'imagina-player' ) }>
					<NumberInput
						value={ branding.logo_height }
						min={ 8 }
						max={ 80 }
						suffix="px"
						onChange={ ( value ) => set( { logo_height: value } ) }
					/>
				</Field>
			</Card>
		</>
	);
}

export function AdvancedPanel( { settings, onChange }: PanelProps ) {
	const advanced = settings.advanced;
	const set = ( patch: Partial< SettingsPayload[ 'advanced' ] > ): void =>
		onChange( { advanced: { ...advanced, ...patch } } );

	return (
		<Card title={ __( 'Advanced', 'imagina-player' ) }>
			<div className="imgpa-toggles">
				<Toggle
					label={ __(
						'Load the bundled stylesheet',
						'imagina-player'
					) }
					help={ __(
						'Turn off only if your theme styles the player itself.',
						'imagina-player'
					) }
					checked={ advanced.load_frontend_css }
					onChange={ ( value ) =>
						set( { load_frontend_css: value } )
					}
				/>
				<Toggle
					label={ __(
						'Only start a player when it scrolls near the viewport',
						'imagina-player'
					) }
					checked={ advanced.lazy_init }
					onChange={ ( value ) => set( { lazy_init: value } ) }
				/>
			</div>

			<Field
				label={ __( 'Custom CSS', 'imagina-player' ) }
				help={ __(
					'Added after the player stylesheet, on pages that contain a player.',
					'imagina-player'
				) }
				wide
			>
				<TextArea
					className="imgpa-textarea"
					rows={ 8 }
					spellCheck={ false }
					value={ advanced.custom_css }
					placeholder={
						'.imgp__play { box-shadow: 0 2px 12px rgb(0 0 0 / 20%); }'
					}
					onChange={ ( event ) =>
						set( { custom_css: event.target.value } )
					}
				/>
			</Field>

			<Field label={ __( 'Shortcode', 'imagina-player' ) } wide>
				<code className="imgpa-code">
					[imagina_player src=&quot;https://…/track.mp3&quot;
					title=&quot;…&quot; artist=&quot;…&quot;
					preset=&quot;default&quot;]
				</code>
			</Field>

			<Field label={ __( 'Version', 'imagina-player' ) }>
				<span className="imgpa-hint">{ settings.system.version }</span>
			</Field>
		</Card>
	);
}
