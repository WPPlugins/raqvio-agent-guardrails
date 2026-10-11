import { __, _n, sprintf } from '@wordpress/i18n';
import { Button, Card, CardBody, CardHeader } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { useDispatch } from '@wordpress/data';
import { applyFilters } from '@wordpress/hooks';
import { api, config } from '../api';
import { STORE } from '../store';
import {
	DecisionBadge,
	ErrorNotice,
	Loading,
	PageHeader,
	RiskBadge,
	RISK_LABELS,
	Upsell,
	formatDate,
} from '../components/ui';

const link = ( slug ) => `${ config.adminUrl }admin.php?page=${ slug }`;

export default function Dashboard() {
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const { setKillSwitch } = useDispatch( STORE );

	const load = () => api( '/dashboard' ).then( setData ).catch( setError );
	useEffect( () => {
		load();
	}, [] );

	const toggleKill = async ( enabled, mins = 0 ) => {
		setBusy( true );
		try {
			await setKillSwitch( enabled, mins );
			await load();
		} catch ( e ) {
			setError( e );
		}
		setBusy( false );
	};

	if ( error && ! data ) {
		return (
			<>
				<PageHeader
					title={ __(
						'Raqvio Agent Guardrails',
						'raqvio-agent-guardrails'
					) }
				/>
				<ErrorNotice error={ error } />
			</>
		);
	}
	if ( ! data ) {
		return (
			<>
				<PageHeader
					title={ __(
						'Raqvio Agent Guardrails',
						'raqvio-agent-guardrails'
					) }
				/>
				<Loading />
			</>
		);
	}

	const d24 = data.decisions_24h;

	return (
		<>
			<PageHeader
				title={ __(
					'Raqvio Agent Guardrails',
					'raqvio-agent-guardrails'
				) }
			/>
			<ErrorNotice error={ error } />

			<div
				className={ `raqvio-ag-kill ${
					data.kill_switch ? 'is-on' : ''
				}` }
			>
				<div>
					<strong>
						{ data.kill_switch
							? __(
									'Kill switch is ON — all AI agent actions are blocked.',
									'raqvio-agent-guardrails'
							  )
							: __(
									'Kill switch is off — agents act within their permissions.',
									'raqvio-agent-guardrails'
							  ) }
					</strong>
					{ data.kill_switch && data.kill_switch_until > 0 && (
						<span>
							{ ' ' }
							{ sprintf(
								/* translators: %s: date */
								__(
									'Turns off automatically at %s.',
									'raqvio-agent-guardrails'
								),
								new Date(
									data.kill_switch_until * 1000
								).toLocaleString()
							) }
						</span>
					) }
				</div>
				<div className="raqvio-ag-kill__actions">
					{ data.kill_switch ? (
						<Button
							variant="primary"
							isBusy={ busy }
							disabled={ busy }
							onClick={ () => toggleKill( false ) }
						>
							{ __( 'Turn off', 'raqvio-agent-guardrails' ) }
						</Button>
					) : (
						<>
							<Button
								variant="primary"
								isDestructive
								isBusy={ busy }
								disabled={ busy }
								onClick={ () => toggleKill( true ) }
							>
								{ __(
									'Block all agents',
									'raqvio-agent-guardrails'
								) }
							</Button>
							<Button
								variant="secondary"
								disabled={ busy }
								onClick={ () => toggleKill( true, 60 ) }
							>
								{ __(
									'Block for 1 hour',
									'raqvio-agent-guardrails'
								) }
							</Button>
						</>
					) }
				</div>
			</div>

			{ data.latest_risky_denial && (
				<Upsell id="risky_denial">
					{ sprintf(
						/* translators: 1: agent, 2: ability */
						__(
							'%1$s tried %2$s and was denied. With Pro you can send risky actions like this for human approval instead of a flat deny.',
							'raqvio-agent-guardrails'
						),
						data.latest_risky_denial.agent_name,
						data.latest_risky_denial.ability
					) }
				</Upsell>
			) }

			<div className="raqvio-ag-grid">
				<Card>
					<CardHeader>
						<h2>
							{ __( 'Last 24 hours', 'raqvio-agent-guardrails' ) }
						</h2>
					</CardHeader>
					<CardBody>
						<ul className="raqvio-ag-stats">
							<li>
								<span className="raqvio-ag-stat">
									{ d24.allow }
								</span>
								{ __( 'allowed', 'raqvio-agent-guardrails' ) }
							</li>
							<li>
								<span className="raqvio-ag-stat raqvio-ag-stat--bad">
									{ d24.deny }
								</span>
								{ __( 'denied', 'raqvio-agent-guardrails' ) }
							</li>
							{ config.isPro && (
								<li>
									<span className="raqvio-ag-stat raqvio-ag-stat--warn">
										{ d24.require_approval }
									</span>
									{ __(
										'sent for approval',
										'raqvio-agent-guardrails'
									) }
								</li>
							) }
						</ul>
						{ config.isPro && data.pending_approvals > 0 && (
							<p>
								<a href={ link( 'raqvio-ag-approvals' ) }>
									{ sprintf(
										/* translators: %d: count */
										__(
											'%d approvals waiting for you',
											'raqvio-agent-guardrails'
										),
										data.pending_approvals
									) }
								</a>
							</p>
						) }
					</CardBody>
				</Card>

				<Card>
					<CardHeader>
						<h2>
							{ __(
								'Abilities by risk',
								'raqvio-agent-guardrails'
							) }
						</h2>
					</CardHeader>
					<CardBody>
						<ul className="raqvio-ag-stats">
							{ Object.keys( RISK_LABELS ).map( ( r ) => (
								<li key={ r }>
									<span className="raqvio-ag-stat">
										{ data.abilities[ r ] || 0 }
									</span>
									<RiskBadge risk={ r } />
								</li>
							) ) }
						</ul>
						<a href={ link( 'raqvio-ag-abilities' ) }>
							{ __(
								'Review abilities',
								'raqvio-agent-guardrails'
							) }
						</a>
					</CardBody>
				</Card>

				<Card>
					<CardHeader>
						<h2>{ __( 'Agents', 'raqvio-agent-guardrails' ) }</h2>
					</CardHeader>
					<CardBody>
						<p className="raqvio-ag-stat-line">
							{ sprintf(
								/* translators: %d: count */ _n(
									'%d agent',
									'%d agents',
									data.agents,
									'raqvio-agent-guardrails'
								),
								data.agents
							) }
						</p>
						<a href={ link( 'raqvio-ag-agents' ) }>
							{ __( 'Manage agents', 'raqvio-agent-guardrails' ) }
						</a>
					</CardBody>
				</Card>

				<Card>
					<CardHeader>
						<h2>
							{ __( 'Hardening', 'raqvio-agent-guardrails' ) }
						</h2>
					</CardHeader>
					<CardBody>
						<ul className="raqvio-ag-stats">
							<li>
								<span className="raqvio-ag-stat raqvio-ag-stat--good">
									{ data.hardening.pass }
								</span>
								{ __( 'pass', 'raqvio-agent-guardrails' ) }
							</li>
							<li>
								<span className="raqvio-ag-stat raqvio-ag-stat--warn">
									{ data.hardening.warn }
								</span>
								{ __( 'warnings', 'raqvio-agent-guardrails' ) }
							</li>
							<li>
								<span className="raqvio-ag-stat raqvio-ag-stat--bad">
									{ data.hardening.fail }
								</span>
								{ __( 'failures', 'raqvio-agent-guardrails' ) }
							</li>
						</ul>
						<a href={ link( 'raqvio-ag-settings' ) + '#hardening' }>
							{ __(
								'View checklist',
								'raqvio-agent-guardrails'
							) }
						</a>
					</CardBody>
				</Card>

				{ data.readiness && (
					<Card>
						<CardHeader>
							<h2>
								{ __(
									'Catalog readiness',
									'raqvio-agent-guardrails'
								) }
							</h2>
						</CardHeader>
						<CardBody>
							<p className="raqvio-ag-stat-line">
								{ null === data.readiness.score
									? __(
											'Not scanned yet.',
											'raqvio-agent-guardrails'
									  )
									: sprintf(
											/* translators: 1: score, 2: product count */
											__(
												'Score %1$d / 100 across %2$d products',
												'raqvio-agent-guardrails'
											),
											data.readiness.score,
											data.readiness.products
									  ) }
							</p>
							<a href={ link( 'raqvio-ag-readiness' ) }>
								{ __(
									'Open readiness',
									'raqvio-agent-guardrails'
								) }
							</a>
						</CardBody>
					</Card>
				) }

				{ applyFilters( 'raqvio-ag.dashboardCards', null, data ) }
			</div>

			<Card className="raqvio-ag-section">
				<CardHeader>
					<h2>
						{ __(
							'Recent agent activity',
							'raqvio-agent-guardrails'
						) }
					</h2>
				</CardHeader>
				<CardBody>
					{ data.recent.length === 0 ? (
						<p>
							{ __(
								'No agent activity yet. Actions by AI agents will appear here.',
								'raqvio-agent-guardrails'
							) }
						</p>
					) : (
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
												'Ability',
												'raqvio-agent-guardrails'
											) }
										</th>
										<th>
											{ __(
												'Decision',
												'raqvio-agent-guardrails'
											) }
										</th>
									</tr>
								</thead>
								<tbody>
									{ data.recent.map( ( e ) => (
										<tr key={ e.id }>
											<td>
												{ formatDate( e.created_at ) }
											</td>
											<td>{ e.agent_name }</td>
											<td>
												<code>{ e.ability }</code>
											</td>
											<td>
												<DecisionBadge
													decision={ e.decision }
												/>
											</td>
										</tr>
									) ) }
								</tbody>
							</table>
						</div>
					) }
					<p>
						<a href={ link( 'raqvio-ag-audit' ) }>
							{ __(
								'Full audit log',
								'raqvio-agent-guardrails'
							) }
						</a>
					</p>
				</CardBody>
			</Card>
		</>
	);
}
