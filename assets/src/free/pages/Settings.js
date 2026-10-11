import { __ } from '@wordpress/i18n';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	Notice,
	SelectControl,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';
import { applyFilters } from '@wordpress/hooks';
import { api } from '../api';
import { STORE } from '../store';
import {
	ErrorNotice,
	Loading,
	PageHeader,
	RiskBadge,
	RISK_LABELS,
	StatusBadge,
} from '../components/ui';

function Hardening() {
	const [ checks, setChecks ] = useState( null );
	const [ error, setError ] = useState( null );
	useEffect( () => {
		api( '/hardening' ).then( setChecks ).catch( setError );
	}, [] );
	return (
		<Card className="raqvio-ag-section" id="hardening">
			<CardHeader>
				<h2>
					{ __(
						'Credential & exposure hardening',
						'raqvio-agent-guardrails'
					) }
				</h2>
			</CardHeader>
			<CardBody>
				<p className="description">
					{ __(
						'Presence-only checks: Raqvio Agent Guardrails never reads, displays or transmits key values.',
						'raqvio-agent-guardrails'
					) }
				</p>
				<ErrorNotice error={ error } />
				{ ! checks ? (
					<Loading />
				) : (
					<ul className="raqvio-ag-checklist">
						{ checks.map( ( c ) => (
							<li key={ c.id } className={ `is-${ c.status }` }>
								<StatusBadge status={ c.status } />
								<div>
									<strong>{ c.label }</strong>
									<p>{ c.message }</p>
									{ c.fix && (
										<p className="description">{ c.fix }</p>
									) }
								</div>
							</li>
						) ) }
					</ul>
				) }
			</CardBody>
		</Card>
	);
}

export default function Settings() {
	const settings = useSelect(
		( select ) => select( STORE ).getSettings(),
		[]
	);
	const { saveSettings } = useDispatch( STORE );
	const [ form, setForm ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ saved, setSaved ] = useState( false );

	useEffect( () => {
		if ( settings && ! form ) {
			setForm( settings );
		}
	}, [ settings, form ] );

	if ( ! form ) {
		return (
			<>
				<PageHeader
					title={ __( 'Settings', 'raqvio-agent-guardrails' ) }
				/>
				<Loading />
			</>
		);
	}

	const set = ( key ) => ( value ) => setForm( { ...form, [ key ]: value } );

	const save = async () => {
		setBusy( true );
		setError( null );
		try {
			const fresh = await saveSettings( form );
			setForm( fresh );
			setSaved( true );
		} catch ( e ) {
			setError( e );
		}
		setBusy( false );
	};

	return (
		<>
			<PageHeader title={ __( 'Settings', 'raqvio-agent-guardrails' ) } />
			<ErrorNotice error={ error } />
			{ saved && (
				<Notice status="success" onRemove={ () => setSaved( false ) }>
					{ __( 'Settings saved.', 'raqvio-agent-guardrails' ) }
				</Notice>
			) }

			<Card className="raqvio-ag-section">
				<CardHeader>
					<h2>{ __( 'Governance', 'raqvio-agent-guardrails' ) }</h2>
				</CardHeader>
				<CardBody>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __(
							'Emergency kill switch',
							'raqvio-agent-guardrails'
						) }
						help={ __(
							'Block every governed agent action immediately.',
							'raqvio-agent-guardrails'
						) }
						checked={ !! form.kill_switch }
						onChange={ ( v ) =>
							setForm( {
								...form,
								kill_switch: v,
								kill_switch_until: 0,
							} )
						}
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __(
							'Govern all ability executions',
							'raqvio-agent-guardrails'
						) }
						help={ __(
							'Off (default): only AI agents are governed — application-password and MCP calls, the AI Agent role, and the Site AI. On: logged-in humans are governed too, using the unknown-agent defaults below.',
							'raqvio-agent-guardrails'
						) }
						checked={ !! form.govern_all }
						onChange={ set( 'govern_all' ) }
					/>
					<h3>
						{ __(
							'Defaults for unknown agents',
							'raqvio-agent-guardrails'
						) }
					</h3>
					<p className="description">
						{ __(
							'Applies to agents you have not mapped, and to agents set to “use risk defaults”.',
							'raqvio-agent-guardrails'
						) }
					</p>
					<div className="raqvio-ag-risk-defaults">
						{ Object.keys( RISK_LABELS ).map( ( risk ) => (
							<div
								key={ risk }
								className="raqvio-ag-risk-defaults__row"
							>
								<RiskBadge risk={ risk } />
								<SelectControl
									__nextHasNoMarginBottom
									__next40pxDefaultSize
									hideLabelFromVision
									label={ RISK_LABELS[ risk ] }
									value={
										form.unknown_agent_defaults[ risk ]
									}
									options={ [
										{
											value: 'allow',
											label: __(
												'Allow',
												'raqvio-agent-guardrails'
											),
										},
										{
											value: 'deny',
											label: __(
												'Deny',
												'raqvio-agent-guardrails'
											),
										},
									] }
									onChange={ ( v ) =>
										setForm( {
											...form,
											unknown_agent_defaults: {
												...form.unknown_agent_defaults,
												[ risk ]: v,
											},
										} )
									}
								/>
							</div>
						) ) }
					</div>
				</CardBody>
			</Card>

			<Card className="raqvio-ag-section">
				<CardHeader>
					<h2>
						{ __( 'Audit & privacy', 'raqvio-agent-guardrails' ) }
					</h2>
				</CardHeader>
				<CardBody>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __(
							'Extra keys to redact',
							'raqvio-agent-guardrails'
						) }
						help={ __(
							'Comma-separated input keys whose values are never logged, in addition to passwords, tokens, keys, card data, emails, phones and addresses.',
							'raqvio-agent-guardrails'
						) }
						value={ ( form.redaction_keys || [] ).join( ', ' ) }
						onChange={ ( v ) =>
							setForm( {
								...form,
								redaction_keys: v
									.split( ',' )
									.map( ( s ) => s.trim() ),
							} )
						}
					/>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						type="number"
						min={ 1 }
						max={ 365 }
						label={ __(
							'Audit log retention (days, 1–365)',
							'raqvio-agent-guardrails'
						) }
						help={ __(
							'Older entries are deleted by a daily background job.',
							'raqvio-agent-guardrails'
						) }
						value={ form.audit_retention_days }
						onChange={ ( v ) =>
							set( 'audit_retention_days' )(
								parseInt( v || '30', 10 )
							)
						}
					/>
					{ applyFilters(
						'raqvio-ag.settingsFields',
						null,
						form,
						setForm
					) }
				</CardBody>
			</Card>

			<Card className="raqvio-ag-section">
				<CardHeader>
					<h2>
						{ __( 'Access & data', 'raqvio-agent-guardrails' ) }
					</h2>
				</CardHeader>
				<CardBody>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __(
							'Let shop managers manage Raqvio Agent Guardrails',
							'raqvio-agent-guardrails'
						) }
						checked={ !! form.shop_manager_access }
						onChange={ set( 'shop_manager_access' ) }
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __(
							'Delete all Raqvio Agent Guardrails data when the plugin is uninstalled',
							'raqvio-agent-guardrails'
						) }
						checked={ !! form.delete_data_on_uninstall }
						onChange={ set( 'delete_data_on_uninstall' ) }
					/>
				</CardBody>
			</Card>

			<p>
				<Button
					variant="primary"
					isBusy={ busy }
					disabled={ busy }
					onClick={ save }
				>
					{ __( 'Save settings', 'raqvio-agent-guardrails' ) }
				</Button>
			</p>

			<Hardening />
		</>
	);
}
