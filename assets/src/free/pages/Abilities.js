import { __ } from '@wordpress/i18n';
import {
	Button,
	CheckboxControl,
	SearchControl,
	SelectControl,
} from '@wordpress/components';
import { useMemo, useState } from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';
import { api } from '../api';
import { STORE } from '../store';
import {
	Badge,
	ErrorNotice,
	Loading,
	PageHeader,
	RiskBadge,
	RISK_LABELS,
} from '../components/ui';

const RISK_SOURCE_LABELS = {
	override: __( 'Set by admin', 'raqvio-agent-guardrails' ),
	known: __( 'Curated', 'raqvio-agent-guardrails' ),
	heuristic: __( 'Heuristic', 'raqvio-agent-guardrails' ),
};

export default function Abilities() {
	const abilities = useSelect(
		( select ) => select( STORE ).getAbilities(),
		[]
	);
	const { refreshAbilities, setAbilities } = useDispatch( STORE );
	const [ search, setSearch ] = useState( '' );
	const [ riskFilter, setRiskFilter ] = useState( '' );
	const [ busy, setBusy ] = useState( '' );
	const [ error, setError ] = useState( null );

	const rows = useMemo( () => {
		if ( ! abilities ) {
			return [];
		}
		const q = search.toLowerCase();
		return abilities.filter(
			( a ) =>
				( ! riskFilter || a.risk === riskFilter ) &&
				( ! q ||
					a.name.includes( q ) ||
					a.label.toLowerCase().includes( q ) ||
					( a.source || '' ).toLowerCase().includes( q ) )
		);
	}, [ abilities, search, riskFilter ] );

	const saveMeta = async ( ability, data ) => {
		setBusy( ability );
		setError( null );
		try {
			setAbilities(
				await api( '/abilities/meta', {
					method: 'POST',
					data: { ability, ...data },
				} )
			);
		} catch ( e ) {
			setError( e );
		}
		setBusy( '' );
	};

	const riskOptions = [
		{ value: '', label: __( 'Detected', 'raqvio-agent-guardrails' ) },
		...Object.entries( RISK_LABELS ).map( ( [ value, label ] ) => ( {
			value,
			label,
		} ) ),
	];

	return (
		<>
			<PageHeader
				title={ __( 'Abilities', 'raqvio-agent-guardrails' ) }
				actions={
					<Button
						variant="secondary"
						onClick={ () => refreshAbilities( true ) }
					>
						{ __( 'Re-scan abilities', 'raqvio-agent-guardrails' ) }
					</Button>
				}
			/>
			<p className="raqvio-ag-intro">
				{ __(
					'Everything AI agents can do on this site, registered through the WordPress Abilities API. Risk decides the default policy for unknown agents; override it when our classification is wrong.',
					'raqvio-agent-guardrails'
				) }
			</p>
			<ErrorNotice error={ error } />
			<div className="raqvio-ag-toolbar">
				<SearchControl
					__nextHasNoMarginBottom
					value={ search }
					onChange={ setSearch }
					label={ __(
						'Search abilities',
						'raqvio-agent-guardrails'
					) }
				/>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Risk', 'raqvio-agent-guardrails' ) }
					value={ riskFilter }
					onChange={ setRiskFilter }
					options={ [
						{
							value: '',
							label: __( 'All risks', 'raqvio-agent-guardrails' ),
						},
						...Object.entries( RISK_LABELS ).map(
							( [ value, label ] ) => ( { value, label } )
						),
					] }
				/>
			</div>
			{ ! abilities ? (
				<Loading />
			) : (
				<div className="raqvio-ag-table-wrap">
					<table className="widefat striped raqvio-ag-abilities">
						<thead>
							<tr>
								<th>
									{ __(
										'Ability',
										'raqvio-agent-guardrails'
									) }
								</th>
								<th>
									{ __(
										'Source',
										'raqvio-agent-guardrails'
									) }
								</th>
								<th>
									{ __(
										'Exposure',
										'raqvio-agent-guardrails'
									) }
								</th>
								<th>
									{ __( 'Risk', 'raqvio-agent-guardrails' ) }
								</th>
								<th>
									{ __(
										'Override',
										'raqvio-agent-guardrails'
									) }
								</th>
								<th>
									{ __(
										'Sensitive',
										'raqvio-agent-guardrails'
									) }
								</th>
							</tr>
						</thead>
						<tbody>
							{ rows.map( ( a ) => (
								<tr key={ a.name }>
									<td>
										<strong>{ a.label }</strong>
										<br />
										<code>{ a.name }</code>
										<p className="description">
											{ a.description }
										</p>
										{ a.write_fields.length > 0 && (
											<p className="description">
												{ __(
													'Write-like inputs:',
													'raqvio-agent-guardrails'
												) }{ ' ' }
												{ a.write_fields.join( ', ' ) }
											</p>
										) }
									</td>
									<td>
										{ a.source }
										<br />
										<span className="description">
											{ a.category }
										</span>
									</td>
									<td>
										{ a.public && (
											<Badge tone="warn">
												{ __(
													'Public / MCP',
													'raqvio-agent-guardrails'
												) }
											</Badge>
										) }{ ' ' }
										{ a.show_in_rest && (
											<Badge>
												{ __(
													'REST',
													'raqvio-agent-guardrails'
												) }
											</Badge>
										) }
										{ a.mcp_only && (
											<p className="description">
												{ __(
													'WooCommerce MCP endpoint only',
													'raqvio-agent-guardrails'
												) }
											</p>
										) }
									</td>
									<td>
										<RiskBadge risk={ a.risk } />
										{ a.non_reversible && (
											<p className="description raqvio-ag-danger-text">
												{ __(
													'Not reversible',
													'raqvio-agent-guardrails'
												) }
											</p>
										) }
										<p className="description">
											{
												RISK_SOURCE_LABELS[
													a.risk_source
												]
											}
										</p>
									</td>
									<td>
										<SelectControl
											__nextHasNoMarginBottom
											__next40pxDefaultSize
											hideLabelFromVision
											label={ __(
												'Risk override',
												'raqvio-agent-guardrails'
											) }
											value={ a.risk_override || '' }
											disabled={ busy === a.name }
											options={ riskOptions }
											onChange={ ( value ) =>
												saveMeta( a.name, {
													risk_override: value,
												} )
											}
										/>
									</td>
									<td>
										<CheckboxControl
											__nextHasNoMarginBottom
											label={ __(
												'Never log input',
												'raqvio-agent-guardrails'
											) }
											checked={ a.sensitive }
											disabled={ busy === a.name }
											onChange={ ( sensitive ) =>
												saveMeta( a.name, {
													sensitive,
												} )
											}
										/>
									</td>
								</tr>
							) ) }
							{ rows.length === 0 && (
								<tr>
									<td colSpan="6">
										{ __(
											'No abilities match.',
											'raqvio-agent-guardrails'
										) }
									</td>
								</tr>
							) }
						</tbody>
					</table>
				</div>
			) }
		</>
	);
}
