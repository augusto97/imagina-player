import apiFetch from '@wordpress/api-fetch';

import type { AdminBoot, Preset, SettingsPayload } from './types';

export function boot(): AdminBoot {
	return (
		window.imaginaPlayerAdmin ?? {
			restUrl: '',
			nonce: '',
			frontendCss: '',
			frontendJs: '',
			frameCss: '',
			assetUrl: '',
			frontendChunks: [],
			docsUrl: '',
		}
	);
}

export function loadSettings(): Promise< SettingsPayload > {
	return apiFetch( {
		path: '/imagina-player/v1/settings',
	} ) as Promise< SettingsPayload >;
}

export function saveSettings(
	settings: Partial< SettingsPayload >
): Promise< SettingsPayload > {
	return apiFetch( {
		path: '/imagina-player/v1/settings',
		method: 'POST',
		data: settings,
	} ) as Promise< SettingsPayload >;
}

export function renderPreview(
	preset: Preset,
	medium: 'audio' | 'video' = 'audio',
	video?: Record< string, unknown >
): Promise< { html: string; peaks: string } > {
	return apiFetch( {
		path: '/imagina-player/v1/preview',
		method: 'POST',
		data: { preset, medium, video },
	} ) as Promise< { html: string; peaks: string } >;
}

export interface DiagnosisStep {
	step: string;
	ok: boolean;
	detail?: string;
	error?: string;
	/**
	 * Set when a step failed and it does not matter, saying why.
	 *
	 * Some hosts cut the last few kilobytes off a range that ends at the last
	 * byte of a file. The request genuinely fails and measuring genuinely
	 * copes, so neither "ok" nor "FAILED" is the truth about it.
	 */
	handled?: string;
	seconds?: number;
	status?: number;
	type?: string;
	length?: string;
	acceptsRanges?: string;
	contentRange?: string;
	bytes?: number;
}

export interface Diagnosis {
	environment: Record< string, unknown >;
	steps: DiagnosisStep[];
}

/**
 * Ask this server what happens when it goes for a file.
 *
 * Reaching it at all is part of the answer: it has the same shape as the route
 * that fetches a remote file — a URL inside a query string — which is a shape
 * security layers are suspicious of. A gateway error here means the request
 * never reached PHP, and nothing in PHP's settings can change that.
 * @param src
 */
export function diagnoseFile( src: string ): Promise< Diagnosis > {
	return apiFetch( {
		path:
			'/imagina-player/v1/peaks/diagnose?src=' +
			encodeURIComponent( src ),
	} ) as Promise< Diagnosis >;
}

export interface PendingWaveforms {
	pending: Array< {
		id: number;
		title: string;
		/** So the browser can fetch it when the server cannot measure it. */
		url: string;
		bytes: number;
	} >;
	total: number;
	available: boolean;
}

export function listPendingWaveforms(): Promise< PendingWaveforms > {
	return apiFetch( {
		path: '/imagina-player/v1/peaks/pending',
	} ) as Promise< PendingWaveforms >;
}

export function generateWaveform( attachmentId: number ): Promise< unknown > {
	return apiFetch( {
		path: '/imagina-player/v1/peaks/generate',
		method: 'POST',
		data: { attachmentId },
	} );
}

export interface SelfCheckResult {
	status: 'pass' | 'fail' | 'warn' | 'skip';
	summary: string;
	checks: Array< {
		id: string;
		label: string;
		status: 'pass' | 'fail' | 'warn' | 'skip';
		detail: string;
	} >;
}

/**
 * Ask the site to try to break into its own vault and report what happened.
 */
export function runProtectionSelfCheck(): Promise< SelfCheckResult > {
	return apiFetch( {
		path: '/imagina-player/v1/protection/self-check',
		method: 'POST',
	} ) as Promise< SelfCheckResult >;
}

/** How an address stands with one of the services it is sent on to. */
export interface LeadDelivery {
	state: 'sent' | 'waiting' | 'failed';
	message: string;
}

export interface Lead {
	id: number;
	email: string;
	list: string;
	source_url: string;
	created_at: string;
	delivery: Record< string, LeadDelivery >;
	/** In line, for the next run. */
	queued: boolean;
}

export interface LeadPage {
	rows: Lead[];
	total: number;
	lists: string[];
	/** How many some service has not taken yet. */
	unsent: number;
	/** Whether any service is switched on. */
	sending: boolean;
}

export function listLeads( page = 1, list = '' ): Promise< LeadPage > {
	const query = new URLSearchParams( {
		page: String( page ),
		perPage: '50',
	} );

	if ( list ) {
		query.set( 'list', list );
	}

	return apiFetch( {
		path: '/imagina-player/v1/leads?' + query.toString(),
	} ) as Promise< LeadPage >;
}

/**
 * Send an address on again, or every one that did not get there.
 * @param id 0 for all of them.
 */
export function resendLeads( id = 0 ): Promise< { queued: number } > {
	return apiFetch( {
		path: '/imagina-player/v1/leads/resend',
		method: 'POST',
		data: { id },
	} ) as Promise< { queued: number } >;
}

export function deleteLead( id: number ): Promise< unknown > {
	return apiFetch( {
		path: '/imagina-player/v1/leads?id=' + id,
		method: 'DELETE',
	} );
}

/**
 * Download the captured addresses as a CSV file.
 *
 * Fetched rather than linked. A link carried the nonce minted when the page
 * loaded, and an admin who left the screen open past its lifetime clicked it
 * and saved WordPress's refusal under the name of the export. Through
 * `apiFetch` the nonce is current — it renews it when it has to — and the
 * file is handed to the browser to save once it has actually arrived.
 * @param list
 */
export async function downloadLeads( list: string ): Promise< void > {
	const query = new URLSearchParams();

	if ( list ) {
		query.set( 'list', list );
	}

	const response = ( await apiFetch( {
		path:
			'/imagina-player/v1/leads/export' +
			( query.toString() ? '?' + query.toString() : '' ),
		parse: false,
	} ) ) as Response;

	if ( ! response.ok ) {
		throw new Error( 'export-' + response.status );
	}

	const url = URL.createObjectURL( await response.blob() );
	const link = document.createElement( 'a' );

	link.href = url;
	link.download = 'imagina-player-leads.csv';
	document.body.appendChild( link );
	link.click();
	link.remove();
	window.setTimeout( () => URL.revokeObjectURL( url ), 1000 );
}

/**
 * Store a waveform measured here, in this browser.
 *
 * The way out for a host with no ffmpeg: the visitor-side fallback refuses
 * anything large, and rightly so, but the person running the site can afford
 * the download once so that nobody else has to.
 * @param attachmentId
 * @param peaks
 * @param duration
 */
/**
 * Store a measured waveform.
 *
 * The address goes too, because a track played from one has no attachment to
 * key against — and this used to send only the id, so a waveform measured for
 * an address was stored under attachment zero, which is nothing at all.
 *
 * @param attachmentId The upload it belongs to, or zero.
 * @param peaks        The measured values.
 * @param duration     How long the track is.
 * @param src          Where it plays from, when it is not an upload.
 */
export function storeWaveform(
	attachmentId: number,
	peaks: number[],
	duration: number,
	src = ''
): Promise< unknown > {
	return apiFetch( {
		path: '/imagina-player/v1/peaks/store',
		method: 'POST',
		data: { attachmentId, peaks, duration, src },
	} );
}

export type ServiceName =
	| 'mailchimp'
	| 'brevo'
	| 'mailerlite'
	| 'fluentcrm'
	| 'webhook'
	| 'transcription';

export type ServiceSettings = Record< string, string | boolean >;

export interface DeliveryLog {
	ok: boolean;
	message: string;
	email: string;
	attempt: number;
	time: number;
}

export interface IntegrationsPayload {
	services: Record< ServiceName, ServiceSettings >;
	log: Partial< Record< ServiceName, DeliveryLog > >;
	fluentcrm: boolean;
}

export function loadIntegrations(): Promise< IntegrationsPayload > {
	return apiFetch( {
		path: '/imagina-player/v1/integrations',
	} ) as Promise< IntegrationsPayload >;
}

export function saveIntegrations(
	services: Record< ServiceName, ServiceSettings >
): Promise< IntegrationsPayload > {
	return apiFetch( {
		path: '/imagina-player/v1/integrations',
		method: 'POST',
		data: services,
	} ) as Promise< IntegrationsPayload >;
}

export function testIntegration(
	service: ServiceName
): Promise< { ok: boolean; message: string } > {
	return apiFetch( {
		path: '/imagina-player/v1/integrations/test',
		method: 'POST',
		data: { service },
	} ) as Promise< { ok: boolean; message: string } >;
}

/** One player on one page, over a period. */
export interface StatsRow {
	key: string;
	post: number;
	title: string;
	duration: number;
	plays: number;
	seconds: number;
	complete: number;
	click: number;
	page: string;
	pageUrl: string;
}

export interface StatsSummary {
	enabled: boolean;
	rows: StatsRow[];
	/** Day (Y-m-d, UTC) => plays, every day of the period present. */
	daily: Record< string, number >;
}

export interface StatsDetail {
	/** Share of viewings still going at each hundredth of the file, 0 to 1. */
	retention: number[];
	reach: number[];
	/** Layer index => presses. */
	clicks: Record< string, number >;
	layers: Array< { type: string; label: string } >;
}

export function loadStats( days: number ): Promise< StatsSummary > {
	return apiFetch( {
		path: `/imagina-player/v1/stats?days=${ days }`,
	} ) as Promise< StatsSummary >;
}

export function loadStatsDetail(
	key: string,
	post: number,
	days: number
): Promise< StatsDetail > {
	return apiFetch( {
		path: `/imagina-player/v1/stats/detail?key=${ encodeURIComponent(
			key
		) }&post=${ post }&days=${ days }`,
	} ) as Promise< StatsDetail >;
}

export async function downloadStats( days: number ): Promise< void > {
	const response = ( await apiFetch( {
		path: `/imagina-player/v1/stats/export?days=${ days }`,
		parse: false,
	} ) ) as Response;

	if ( ! response.ok ) {
		throw new Error( 'export-' + response.status );
	}

	const url = URL.createObjectURL( await response.blob() );
	const link = document.createElement( 'a' );

	link.href = url;
	link.download = 'imagina-player-stats.csv';
	document.body.appendChild( link );
	link.click();
	link.remove();
	window.setTimeout( () => URL.revokeObjectURL( url ), 1000 );
}

/** Another plugin whose players are in this site. */
export interface OtherPlugin {
	id: string;
	name: string;
	/** Running now, and drawing its own. */
	active: boolean;
	/** When its players were copied to be played here; 0 when they are not. */
	since: number;
	players: Array< {
		id: number;
		title: string;
		kind: 'audio' | 'station' | 'list' | 'stations';
		closed: boolean;
		empty: boolean;
		/** The same as a block of this plugin, to paste in the editor. */
		block: string;
	} >;
	pages: Array< { title: string; url: string } >;
	more: boolean;
}

export function loadTakeover(): Promise< OtherPlugin[] > {
	return apiFetch( {
		path: '/imagina-player/v1/takeover',
	} ) as Promise< OtherPlugin[] >;
}

export function setTakeover(
	source: string,
	on: boolean
): Promise< OtherPlugin[] > {
	return apiFetch( {
		path: '/imagina-player/v1/takeover',
		method: 'POST',
		data: { source, on },
	} ) as Promise< OtherPlugin[] >;
}

export function previewOther(
	source: string,
	id: number
): Promise< { html: string; peaks: string } > {
	return apiFetch( {
		path: `/imagina-player/v1/takeover/preview?source=${ encodeURIComponent(
			source
		) }&id=${ id }`,
	} ) as Promise< { html: string; peaks: string } >;
}
