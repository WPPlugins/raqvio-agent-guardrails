import { __, sprintf } from '@wordpress/i18n';
import { Button, Modal } from '@wordpress/components';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { applyFilters } from '@wordpress/hooks';
import { api, apiPaged, config } from '../api';
import {
	DecisionBadge,
	ErrorNotice,
	Loading,
	PageHeader,
	Pagination,
	RiskBadge,
	StatusBadge,
	Upsell,
	formatDate,
} from '../components/ui';

function EntryDetail( { entry, onClose, reload } ) {
	return (
		<Modal
			title={ sprintf(
				/* translators: %d: entry id */ __(
					'Audit entry #%d',
					'raqvio-agent-guardrails'
				),
				entry.id
			) }
			onRequestClose={ onClose }
			className="raqvio-ag-modal raqvio-ag-modal--wide"
		>
			<dl className="raqvio-ag-dl">
				<dt>{ __( 'When', 'raqvio-agent-guardrails' ) }</dt>
				<dd>{ formatDate( entry.created_at ) }</dd>
				<dt>{ __( 'Agent', 'raqvio-agent-guardrails' ) }</dt>
				<dd>
					{ entry.agent_name }
					{ entry.user_login && ` (${ entry.user_login })` }
				</dd>
				<dt>{ __( 'Channel', 'raqvio-agent-guardrails' ) }</dt>
				<dd>{ entry.channel }</dd>
				<dt>{ __( 'Ability', 'raqvio-agent-guardrails' ) }</dt>
				<dd>
					<code>{ entry.ability }</code>{ ' ' }
					<RiskBadge risk={ entry.risk } />
				</dd>
				<dt>{ __( 'Decision', 'raqvio-agent-guardrails' ) }</dt>
				<dd>
					<DecisionBadge decision={ entry.decision } />{ ' ' }
					{ ! entry.enforced &&
						__(
							'(audit-only, not enforced)',
							'raqvio-agent-guardrails'
						) }
				</dd>
				<dt>{ __( 'Reason', 'raqvio-agent-guardrails' ) }</dt>
				<dd>{ entry.reason || '—' }</dd>
				<dt>{ __( 'Status', 'raqvio-agent-guardrails' ) }</dt>
				<dd>
					<StatusBadge status={ entry.status } />
				</dd>
				<dt>{ __( 'Result', 'raqvio-agent-guardrails' ) }</dt>
				<dd>{ entry.result_summary || '—' }</dd>
				<dt>{ __( 'Duration', 'raqvio-agent-guardrails' ) }</dt>
				<dd>{ entry.duration_ms } ms</dd>
				<dt>{ __( 'Request id', 'raqvio-agent-guardrails' ) }</dt>
				<dd>
					<code>{ entry.request_id }</code>
				</dd>
				{ entry.approval_id && (
					<>
						<dt>{ __( 'Approval', 'raqvio-agent-guardrails' ) }</dt>
						<dd>#{ entry.approval_id }</dd>
					</>
				) }
			</dl>
			<h3>{ __( 'Input (redacted)', 'raqvio-agent-guardrails' ) }</h3>
			<pre className="raqvio-ag-pre">
				{ JSON.stringify( entry.input, null, 2 ) }
			</pre>
			{ applyFilters(
				'raqvio-ag.auditEntryActions',
				null,
				entry,
				reload
			) }
		</Modal>
	);
}

export default function AuditLog() {
	const [ page, setPage ] = useState( 1 );
	const [ filters, setFilters ] = useState( {} );
	const [ result, setResult ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ open, setOpen ] = useState( null );
	const [ risky, setRisky ] = useState( null );

	const load = useCallback( () => {
		setResult( null );
		apiPaged( '/audit', { page, per_page: 25, ...filters } )
			.then( setResult )
			.catch( setError );
	}, [ page, filters ] );

	useEffect( load, [ load ] );

	useEffect( () => {
		if ( config.showUpsell ) {
			api( '/dashboard' )
				.then( ( d ) => setRisky( d.latest_risky_denial || null ) )
				.catch( () => {} );
		}
	}, [] );

	return (
		<>
			<PageHeader
				title={ __( 'Audit Log', 'raqvio-agent-guardrails' ) }
				actions={ applyFilters(
					'raqvio-ag.auditHeaderActions',
					null,
					filters
				) }
			/>
			<p className="raqvio-ag-intro">
				{ __(
					'Every governed ability execution, with redacted input. Entries older than the retention period in Settings are deleted automatically.',
					'raqvio-agent-guardrails'
				) }
			</p>
			{ risky && (
				<Upsell id="risky_denial">
					{ sprintf(
						/* translators: 1: agent, 2: ability */
						__(
							'%1$s tried %2$s and was denied. With Pro you can send risky actions like this for human approval instead, and roll back agent changes in one click.',
							'raqvio-agent-guardrails'
						),
						risky.agent_name,
						risky.ability
					) }
				</Upsell>
			) }
			{ applyFilters( 'raqvio-ag.auditFilters', null, filters, ( f ) => {
				setPage( 1 );
				setFilters( f );
			} ) }
			<ErrorNotice error={ error } />
			{ ! result ? (
				<Loading />
			) : (
				<>
					<div className="raqvio-ag-table-wrap">
						<table className="widefat striped">
							<thead>
								<tr>
									<th>
										{ __(
											'When',
											'raqvio-agent-guardrails'
										) }
									</th>
									<th>
										{ __(
											'Agent',
											'raqvio-agent-guardrails'
										) }
									</th>
									<th>
										{ __(
											'Channel',
											'raqvio-agent-guardrails'
										) }
									</th>
									<th>
										{ __(
											'Ability',
											'raqvio-agent-guardrails'
										) }
									</th>
									<th>
										{ __(
											'Risk',
											'raqvio-agent-guardrails'
										) }
									</th>
									<th>
										{ __(
											'Decision',
											'raqvio-agent-guardrails'
										) }
									</th>
									<th>
										{ __(
											'Status',
											'raqvio-agent-guardrails'
										) }
									</th>
									<th>
										<span className="screen-reader-text">
											{ __(
												'Details',
												'raqvio-agent-guardrails'
											) }
										</span>
									</th>
								</tr>
							</thead>
							<tbody>
								{ result.items.map( ( e ) => (
									<tr key={ e.id }>
										<td>{ formatDate( e.created_at ) }</td>
										<td>{ e.agent_name }</td>
										<td>{ e.channel }</td>
										<td>
											<code>{ e.ability }</code>
										</td>
										<td>
											<RiskBadge risk={ e.risk } />
										</td>
										<td>
											<DecisionBadge
												decision={ e.decision }
											/>
											{ ! e.enforced && (
												<span className="description">
													{ ' ' }
													{ __(
														'(not enforced)',
														'raqvio-agent-guardrails'
													) }
												</span>
											) }
										</td>
										<td>
											<StatusBadge status={ e.status } />
										</td>
										<td>
											<Button
												variant="link"
												onClick={ () => setOpen( e ) }
											>
												{ __(
													'Details',
													'raqvio-agent-guardrails'
												) }
											</Button>
										</td>
									</tr>
								) ) }
								{ result.items.length === 0 && (
									<tr>
										<td colSpan="8">
											{ __(
												'No entries yet.',
												'raqvio-agent-guardrails'
											) }
										</td>
									</tr>
								) }
							</tbody>
						</table>
					</div>
					<Pagination
						page={ page }
						totalPages={ result.totalPages }
						onChange={ setPage }
					/>
				</>
			) }
			{ open && (
				<EntryDetail
					entry={ open }
					onClose={ () => setOpen( null ) }
					reload={ load }
				/>
			) }
		</>
	);
}
