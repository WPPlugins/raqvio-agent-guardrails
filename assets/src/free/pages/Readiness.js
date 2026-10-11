import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	Notice,
	SelectControl,
} from '@wordpress/components';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { applyFilters } from '@wordpress/hooks';
import { api, apiPaged, config } from '../api';
import {
	ErrorNotice,
	Loading,
	PageHeader,
	Pagination,
	StatusBadge,
	Upsell,
} from '../components/ui';

function scoreTone( score ) {
	if ( score >= 80 ) {
		return 'good';
	}
	return score >= 50 ? 'warn' : 'bad';
}

export default function Readiness() {
	const [ summary, setSummary ] = useState( null );
	const [ products, setProducts ] = useState( null );
	const [ page, setPage ] = useState( 1 );
	const [ issue, setIssue ] = useState( '' );
	const [ error, setError ] = useState( null );
	const [ selected, setSelected ] = useState( [] );

	const loadSummary = useCallback(
		() => api( '/readiness' ).then( setSummary ).catch( setError ),
		[]
	);
	const loadProducts = useCallback( () => {
		apiPaged( '/readiness/products', { page, per_page: 25, issue } )
			.then( setProducts )
			.catch( setError );
	}, [ page, issue ] );

	useEffect( () => {
		loadSummary();
	}, [ loadSummary ] );
	useEffect( loadProducts, [ loadProducts ] );

	// Poll while a scan runs.
	useEffect( () => {
		if ( 'running' !== summary?.scan?.status ) {
			return;
		}
		const t = setInterval( () => {
			api( '/readiness' ).then( ( s ) => {
				setSummary( s );
				if ( 'running' !== s.scan.status ) {
					loadProducts();
				}
			} );
		}, 3000 );
		return () => clearInterval( t );
	}, [ summary?.scan?.status, loadProducts ] );

	const scan = async () => {
		setError( null );
		try {
			await api( '/readiness/scan', { method: 'POST' } );
			loadSummary();
		} catch ( e ) {
			setError( e );
		}
	};

	if ( ! config.hasWoo ) {
		return (
			<>
				<PageHeader
					title={ __(
						'Catalog readiness',
						'raqvio-agent-guardrails'
					) }
				/>
				<Notice status="info" isDismissible={ false }>
					{ __(
						'Catalog readiness needs WooCommerce.',
						'raqvio-agent-guardrails'
					) }
				</Notice>
			</>
		);
	}

	const running = 'running' === summary?.scan?.status;
	const sd = summary?.scan?.structured_data;

	return (
		<>
			<PageHeader
				title={ __( 'Catalog readiness', 'raqvio-agent-guardrails' ) }
				actions={
					<Button
						variant="primary"
						onClick={ scan }
						isBusy={ running }
						disabled={ running }
					>
						{ running
							? __( 'Scanning…', 'raqvio-agent-guardrails' )
							: __(
									'Re-scan catalog',
									'raqvio-agent-guardrails'
							  ) }
					</Button>
				}
			/>
			<p className="raqvio-ag-intro">
				{ __(
					'How well AI shopping agents can read your catalog. The scan is read-only and runs in the background.',
					'raqvio-agent-guardrails'
				) }
			</p>
			<ErrorNotice error={ error } />
			{ ! summary ? (
				<Loading />
			) : (
				<div className="raqvio-ag-grid">
					<Card>
						<CardHeader>
							<h2>
								{ __(
									'Store score',
									'raqvio-agent-guardrails'
								) }
							</h2>
						</CardHeader>
						<CardBody>
							{ null === summary.score ? (
								<p>
									{ __(
										'Not scanned yet. Run a scan to get your score.',
										'raqvio-agent-guardrails'
									) }
								</p>
							) : (
								<p
									className={ `raqvio-ag-score raqvio-ag-score--${ scoreTone(
										summary.score
									) }` }
								>
									{ summary.score }
									<span>/100</span>
								</p>
							) }
							<p className="description">
								{ running
									? sprintf(
											/* translators: 1: processed, 2: total */ __(
												'Scanned %1$d of %2$d products…',
												'raqvio-agent-guardrails'
											),
											summary.scan.processed,
											summary.scan.total
									  )
									: sprintf(
											/* translators: %d: count */ __(
												'%d products scanned.',
												'raqvio-agent-guardrails'
											),
											summary.products
									  ) }
							</p>
							{ sd && (
								<p>
									<StatusBadge status={ sd.status } />{ ' ' }
									{ sd.message }
								</p>
							) }
						</CardBody>
					</Card>
					<Card>
						<CardHeader>
							<h2>
								{ __(
									'Top issues',
									'raqvio-agent-guardrails'
								) }
							</h2>
						</CardHeader>
						<CardBody>
							{ summary.top_issues.length === 0 ? (
								<p>
									{ __(
										'No issues found.',
										'raqvio-agent-guardrails'
									) }
								</p>
							) : (
								<ul className="raqvio-ag-issues">
									{ summary.top_issues.map( ( i ) => (
										<li key={ i.id }>
											<Button
												variant="link"
												onClick={ () => {
													setPage( 1 );
													setIssue( i.id );
												} }
											>
												{ i.label }
											</Button>{ ' ' }
											<span className="raqvio-ag-count">
												{ i.count }
											</span>
										</li>
									) ) }
								</ul>
							) }
						</CardBody>
					</Card>
				</div>
			) }

			{ applyFilters( 'raqvio-ag.readinessPanels', null, {
				selected,
				reload: () => {
					loadSummary();
					loadProducts();
				},
			} ) }
			{ ! config.isPro &&
				summary &&
				summary.score !== null &&
				summary.score < 80 && (
					<Upsell id="readiness_fixer">
						{ __(
							'Pro can draft better titles, descriptions and alt text with your own AI provider, show a preview diff, and apply only what you approve — with rollback.',
							'raqvio-agent-guardrails'
						) }
					</Upsell>
				) }

			<Card className="raqvio-ag-section">
				<CardHeader>
					<h2>{ __( 'Products', 'raqvio-agent-guardrails' ) }</h2>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Issue', 'raqvio-agent-guardrails' ) }
						value={ issue }
						onChange={ ( v ) => {
							setPage( 1 );
							setIssue( v );
						} }
						options={ [
							{
								value: '',
								label: __(
									'All products',
									'raqvio-agent-guardrails'
								),
							},
							...( summary?.top_issues || [] ).map( ( i ) => ( {
								value: i.id,
								label: i.label,
							} ) ),
						] }
					/>
				</CardHeader>
				<CardBody>
					{ ! products ? (
						<Loading />
					) : (
						<>
							<div className="raqvio-ag-table-wrap">
								<table className="widefat striped">
									<thead>
										<tr>
											{ config.isPro && (
												<td className="check-column">
													<span className="screen-reader-text">
														{ __(
															'Select',
															'raqvio-agent-guardrails'
														) }
													</span>
												</td>
											) }
											<th>
												{ __(
													'Product',
													'raqvio-agent-guardrails'
												) }
											</th>
											<th>
												{ __(
													'Score',
													'raqvio-agent-guardrails'
												) }
											</th>
											<th>
												{ __(
													'Issues',
													'raqvio-agent-guardrails'
												) }
											</th>
										</tr>
									</thead>
									<tbody>
										{ products.items.map( ( p ) => (
											<tr key={ p.product_id }>
												{ config.isPro && (
													<th className="check-column">
														<input
															type="checkbox"
															aria-label={ sprintf(
																/* translators: %s: product */ __(
																	'Select %s',
																	'raqvio-agent-guardrails'
																),
																p.name
															) }
															checked={ selected.includes(
																p.product_id
															) }
															onChange={ ( e ) =>
																setSelected(
																	e.target
																		.checked
																		? [
																				...selected,
																				p.product_id,
																		  ]
																		: selected.filter(
																				(
																					id
																				) =>
																					id !==
																					p.product_id
																		  )
																)
															}
														/>
													</th>
												) }
												<td>
													{ p.edit_link ? (
														<a href={ p.edit_link }>
															{ p.name }
														</a>
													) : (
														p.name
													) }
												</td>
												<td>
													<span
														className={ `raqvio-ag-badge raqvio-ag-badge--${ scoreTone(
															p.score
														) }` }
													>
														{ p.score }
													</span>
												</td>
												<td>
													<ul className="raqvio-ag-issue-list">
														{ p.issues.map(
															( i ) => (
																<li
																	key={ i.id }
																>
																	{
																		i.message
																	}
																</li>
															)
														) }
													</ul>
												</td>
											</tr>
										) ) }
										{ products.items.length === 0 && (
											<tr>
												<td colSpan="4">
													{ __(
														'No products to show.',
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
								totalPages={ products.totalPages }
								onChange={ setPage }
							/>
						</>
					) }
				</CardBody>
			</Card>
		</>
	);
}
