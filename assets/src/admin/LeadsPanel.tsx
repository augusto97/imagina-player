/**
 * The addresses players have captured.
 *
 * A table, not a dashboard. There is nothing to configure here and nothing to
 * chart: the questions this screen answers are "who signed up", "from which
 * offer", and "can I have that as a spreadsheet".
 */

import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { dateI18n } from '@wordpress/date';

import { deleteLead, downloadLeads, listLeads, resendLeads } from './api';
import type { Lead, LeadDelivery } from './api';
import { Card, Field, Notice, Select } from './controls';
import type { SettingsPayload } from './types';

const PER_PAGE = 50;

const SERVICES: Record< string, string > = {
	mailchimp: 'Mailchimp',
	brevo: 'Brevo',
	mailerlite: 'MailerLite',
	fluentcrm: 'FluentCRM',
	webhook: 'Webhook',
};

function state( delivery: LeadDelivery ): string {
	if ( 'sent' === delivery.state ) {
		return __( 'sent', 'imagina-player' );
	}

	return 'failed' === delivery.state
		? __( 'not sent', 'imagina-player' )
		: __( 'trying again', 'imagina-player' );
}

/**
 * Where an address has got to: one line for each service.
 * @param props
 * @param props.lead
 */
function Sent( { lead }: { lead: Lead } ) {
	const services = Object.entries( lead.delivery );

	if ( lead.queued ) {
		return (
			<span className="imgpa-sent imgpa-sent--waiting">
				{ __( 'On its way', 'imagina-player' ) }
			</span>
		);
	}

	if ( 0 === services.length ) {
		return <>—</>;
	}

	return (
		<ul className="imgpa-sentlist">
			{ services.map( ( [ service, delivery ] ) => (
				<li key={ service } className="imgpa-sentlist__item">
					<span
						className={ `imgpa-sent imgpa-sent--${ delivery.state }` }
					>
						{ SERVICES[ service ] ?? service }:{ ' ' }
						{ state( delivery ) }
					</span>
					{ delivery.message && (
						<small className="imgpa-sent__why">
							{ delivery.message }
						</small>
					) }
				</li>
			) ) }
		</ul>
	);
}

interface LeadsPanelProps {
	settings: SettingsPayload;
	onChange: ( changes: Partial< SettingsPayload > ) => void;
}

/**
 * How long addresses are kept, in the periods a privacy policy speaks of.
 * @param days What the site has now, which may be one of its own.
 */
function periods( days: number ): Array< { value: string; label: string } > {
	const offered: Array< { value: number; label: string } > = [
		{ value: 0, label: __( 'Until I delete them', 'imagina-player' ) },
		{ value: 90, label: __( '3 months', 'imagina-player' ) },
		{ value: 180, label: __( '6 months', 'imagina-player' ) },
		{ value: 365, label: __( '1 year', 'imagina-player' ) },
		{ value: 730, label: __( '2 years', 'imagina-player' ) },
		{ value: 1825, label: __( '5 years', 'imagina-player' ) },
	];

	if ( ! offered.some( ( { value } ) => value === days ) ) {
		offered.push( {
			value: days,
			label: sprintf(
				/* translators: %d: number of days. */
				__( '%d days', 'imagina-player' ),
				days
			),
		} );
	}

	return offered.map( ( { value, label } ) => ( {
		value: String( value ),
		label,
	} ) );
}

export function LeadsPanel( { settings, onChange }: LeadsPanelProps ) {
	const [ rows, setRows ] = useState< Lead[] >( [] );
	const [ lists, setLists ] = useState< string[] >( [] );
	const [ total, setTotal ] = useState( 0 );
	const [ page, setPage ] = useState( 1 );
	const [ list, setList ] = useState( '' );
	const [ loading, setLoading ] = useState( true );
	const [ error, setError ] = useState( '' );
	const [ exporting, setExporting ] = useState( false );
	const [ exportError, setExportError ] = useState( '' );
	const [ unsent, setUnsent ] = useState( 0 );
	const [ sending, setSending ] = useState( false );
	const [ queued, setQueued ] = useState( 0 );

	useEffect( () => {
		let cancelled = false;

		setLoading( true );

		listLeads( page, list )
			.then( ( result ) => {
				if ( cancelled ) {
					return;
				}

				setRows( result.rows );
				setTotal( result.total );
				setLists( result.lists.filter( Boolean ) );
				setUnsent( result.unsent );
				setSending( result.sending );
				setError( '' );
			} )
			.catch( ( failure ) => {
				if ( cancelled ) {
					return;
				}

				setError(
					failure instanceof Error
						? failure.message
						: __( 'These could not be loaded.', 'imagina-player' )
				);
			} )
			.finally( () => {
				if ( ! cancelled ) {
					setLoading( false );
				}
			} );

		return () => {
			cancelled = true;
		};
	}, [ page, list ] );

	const remove = async ( id: number ): Promise< void > => {
		// Deleting an address someone gave you is not undoable and not
		// recoverable from anywhere else, so it is worth one question.
		if (
			// eslint-disable-next-line no-alert
			! window.confirm(
				__(
					'Delete this address? This cannot be undone.',
					'imagina-player'
				)
			)
		) {
			return;
		}

		try {
			await deleteLead( id );
		} catch {
			// The row stays, which is the truth: nothing was deleted. Saying
			// so is better than a request that fails into silence.
			// eslint-disable-next-line no-alert
			window.alert(
				__(
					'That address could not be deleted. Try again.',
					'imagina-player'
				)
			);

			return;
		}

		setRows( ( current ) => current.filter( ( row ) => row.id !== id ) );
		setTotal( ( current ) => Math.max( 0, current - 1 ) );
	};

	/** @param id 0 for every one that did not get there. */
	const resend = async ( id: number ): Promise< void > => {
		try {
			const result = await resendLeads( id );

			setQueued( result.queued );
			setError( '' );
			setRows( ( current ) =>
				current.map( ( row ) =>
					row.id === id ||
					( ! id &&
						Object.values( row.delivery ).some(
							( { state: how } ) => 'sent' !== how
						) )
						? { ...row, queued: true }
						: row
				)
			);

			if ( ! id ) {
				setUnsent( 0 );
			}
		} catch ( failure ) {
			setError(
				failure instanceof Error
					? failure.message
					: __(
							'That could not be sent. Please try again.',
							'imagina-player'
					  )
			);
		}
	};

	const pages = Math.max( 1, Math.ceil( total / PER_PAGE ) );

	// Nowhere to send them and nothing sent: a column of dashes says nothing.
	const sent =
		sending ||
		rows.some( ( row ) => Object.keys( row.delivery ).length > 0 );

	return (
		<>
			<Card
				title={ __( 'Captured emails', 'imagina-player' ) }
				description={ __(
					'Addresses given through an email gate on a player. Grouped by the list name set on each one.',
					'imagina-player'
				) }
			>
				{ '' !== error && <Notice tone="warn">{ error }</Notice> }

				{ sending && unsent > 0 && (
					<Notice tone="warn">
						<p>
							{ sprintf(
								/* translators: %d: number of addresses. */
								_n(
									'%d address has not reached every service yet. What failed is tried again by itself for a couple of hours; the reason is beside each one.',
									'%d addresses have not reached every service yet. What failed is tried again by itself for a couple of hours; the reason is beside each one.',
									unsent,
									'imagina-player'
								),
								unsent
							) }
						</p>
						<button
							type="button"
							className="imgpa-btn imgpa-btn--ghost"
							onClick={ () => void resend( 0 ) }
						>
							{ __( 'Send them again now', 'imagina-player' ) }
						</button>
					</Notice>
				) }

				{ queued > 0 && (
					<Notice tone="good">
						{ sprintf(
							/* translators: %d: number of addresses. */
							_n(
								'%d address is on its way. Reload this screen in a minute to see how it went.',
								'%d addresses are on their way. Reload this screen in a minute to see how it went.',
								queued,
								'imagina-player'
							),
							queued
						) }
					</Notice>
				) }

				<div className="imgpa-row">
					{ lists.length > 0 && (
						<Select
							name={ __( 'List', 'imagina-player' ) }
							value={ list }
							onChange={ ( value ) => {
								setList( value );
								setPage( 1 );
							} }
							options={ [
								{
									value: '',
									label: __( 'Every list', 'imagina-player' ),
								},
								...lists.map( ( name ) => ( {
									value: name,
									label: name,
								} ) ),
							] }
						/>
					) }

					<button
						type="button"
						className="imgpa-btn imgpa-btn--ghost"
						disabled={ exporting }
						onClick={ () => {
							setExporting( true );
							setExportError( '' );
							downloadLeads( list )
								.catch( () =>
									setExportError(
										__(
											'The file could not be prepared. Reload the page and try again.',
											'imagina-player'
										)
									)
								)
								.finally( () => setExporting( false ) );
						} }
					>
						{ exporting
							? __( 'Preparing…', 'imagina-player' )
							: __( 'Download as CSV', 'imagina-player' ) }
					</button>

					{ exportError && (
						<span
							className="imgpa-hint imgpa-hint--error"
							role="alert"
						>
							{ exportError }
						</span>
					) }

					<span className="imgpa-hint">
						{ loading
							? __( 'Loading…', 'imagina-player' )
							: sprintf(
									/* translators: %d: number of captured addresses. */
									__( '%d in total', 'imagina-player' ),
									total
							  ) }
					</span>
				</div>

				{ ! loading && 0 === rows.length && (
					<Notice tone="info">
						{ __(
							'Nothing yet. Add an email gate to a player under “Overlays and calls to action” in the block, and addresses will appear here.',
							'imagina-player'
						) }
					</Notice>
				) }

				{ rows.length > 0 && (
					<div className="imgpa-tablewrap">
						<table className="imgpa-table">
							<thead>
								<tr>
									<th scope="col">
										{ __( 'Email', 'imagina-player' ) }
									</th>
									<th scope="col">
										{ __( 'List', 'imagina-player' ) }
									</th>
									<th scope="col">
										{ __( 'From', 'imagina-player' ) }
									</th>
									<th scope="col">
										{ __( 'When', 'imagina-player' ) }
									</th>
									{ sent && (
										<th scope="col">
											{ __(
												'Sent to',
												'imagina-player'
											) }
										</th>
									) }
									<th scope="col">
										<span className="imgpa-sr">
											{ __(
												'Actions',
												'imagina-player'
											) }
										</span>
									</th>
								</tr>
							</thead>
							<tbody>
								{ rows.map( ( row ) => (
									<tr key={ row.id }>
										<td className="imgpa-table__email">
											{ row.email }
										</td>
										<td>{ row.list || '—' }</td>
										<td className="imgpa-table__url">
											{ row.source_url ? (
												<a
													href={ row.source_url }
													target="_blank"
													rel="noreferrer"
												>
													{ row.source_url.replace(
														/^https?:\/\//,
														''
													) }
												</a>
											) : (
												'—'
											) }
										</td>
										<td className="imgpa-table__when">
											{ /* Stored in UTC; shown in the
										     site's own time zone, as the
										     rest of the admin is. */ }
											{ row.created_at
												? dateI18n(
														'Y-m-d H:i',
														`${ row.created_at.replace(
															' ',
															'T'
														) }Z`,
														undefined
												  )
												: '—' }
										</td>
										{ sent && (
											<td>
												<Sent lead={ row } />
											</td>
										) }
										<td className="imgpa-table__actions">
											{ sending && ! row.queued && (
												<button
													type="button"
													className="imgpa-btn imgpa-btn--ghost"
													onClick={ () =>
														void resend( row.id )
													}
												>
													{ 0 ===
													Object.keys( row.delivery )
														.length
														? __(
																'Send',
																'imagina-player'
														  )
														: __(
																'Send again',
																'imagina-player'
														  ) }
												</button>
											) }
											<button
												type="button"
												className="imgpa-btn imgpa-btn--danger"
												onClick={ () =>
													void remove( row.id )
												}
											>
												{ __(
													'Delete',
													'imagina-player'
												) }
											</button>
										</td>
									</tr>
								) ) }
							</tbody>
						</table>
					</div>
				) }

				{ pages > 1 && (
					<div className="imgpa-row">
						<button
							type="button"
							className="imgpa-btn imgpa-btn--ghost"
							disabled={ page <= 1 }
							onClick={ () => setPage( page - 1 ) }
						>
							{ __( 'Previous', 'imagina-player' ) }
						</button>
						<span className="imgpa-hint">
							{ sprintf(
								/* translators: 1: current page, 2: total pages. */
								__( 'Page %1$d of %2$d', 'imagina-player' ),
								page,
								pages
							) }
						</span>
						<button
							type="button"
							className="imgpa-btn imgpa-btn--ghost"
							disabled={ page >= pages }
							onClick={ () => setPage( page + 1 ) }
						>
							{ __( 'Next', 'imagina-player' ) }
						</button>
					</div>
				) }
			</Card>

			<Card
				title={ __( 'Privacy', 'imagina-player' ) }
				description={ __(
					'These addresses are personal data. They are included when you export or erase somebody’s data under Tools, and there is a text for your privacy policy under Settings → Privacy.',
					'imagina-player'
				) }
			>
				<Field
					label={ __( 'Keep addresses for', 'imagina-player' ) }
					help={ __(
						'Older ones are deleted from this site once a day, for good. What has already been sent to your mail service stays there.',
						'imagina-player'
					) }
				>
					<Select
						value={ String( settings.leads.keep_days ) }
						options={ periods( settings.leads.keep_days ) }
						onChange={ ( value ) =>
							onChange( {
								leads: { keep_days: Number( value ) },
							} )
						}
					/>
				</Field>
			</Card>
		</>
	);
}
