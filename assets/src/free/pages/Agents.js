import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	Modal,
	Notice,
	RadioControl,
	SelectControl,
	TextControl,
	TextareaControl,
} from '@wordpress/components';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';
import { api, config } from '../api';
import { STORE } from '../store';
import {
	Badge,
	ErrorNotice,
	Loading,
	PageHeader,
	RiskBadge,
	Upsell,
} from '../components/ui';

const DEFAULT_MODE_OPTIONS = [
	{
		value: 'deny',
		label: __(
			'Deny unlisted abilities (recommended)',
			'raqvio-agent-guardrails'
		),
	},
	{
		value: 'risk',
		label: __(
			'Use risk defaults (allow read, deny the rest)',
			'raqvio-agent-guardrails'
		),
	},
	{
		value: 'allow',
		label: __( 'Allow unlisted abilities', 'raqvio-agent-guardrails' ),
	},
];

function IdentityPicker( { value, onChange } ) {
	const [ search, setSearch ] = useState( '' );
	const [ users, setUsers ] = useState( [] );
	const [ passwords, setPasswords ] = useState( null );

	useEffect( () => {
		const t = setTimeout( () => {
			api( '/identities/users', { query: { search } } )
				.then( setUsers )
				.catch( () => setUsers( [] ) );
		}, 250 );
		return () => clearTimeout( t );
	}, [ search ] );

	useEffect( () => {
		if ( 'app_password' === value.binding_type && value.wp_user_id ) {
			setPasswords( null );
			api( '/identities/app-passwords', {
				query: { user_id: value.wp_user_id },
			} )
				.then( setPasswords )
				.catch( () => setPasswords( [] ) );
		}
	}, [ value.binding_type, value.wp_user_id ] );

	const userOptions = [
		{
			value: '',
			label: __( '— Select a user —', 'raqvio-agent-guardrails' ),
		},
		...users.map( ( u ) => ( {
			value: String( u.id ),
			label: `${ u.login } (${
				u.roles.join( ', ' ) ||
				__( 'no role', 'raqvio-agent-guardrails' )
			})`,
		} ) ),
	];
	if (
		value.wp_user_id &&
		! users.some( ( u ) => u.id === value.wp_user_id )
	) {
		userOptions.push( {
			value: String( value.wp_user_id ),
			label: sprintf(
				/* translators: %d: user id */ __(
					'User #%d',
					'raqvio-agent-guardrails'
				),
				value.wp_user_id
			),
		} );
	}

	return (
		<>
			<RadioControl
				label={ __( 'Identity', 'raqvio-agent-guardrails' ) }
				selected={ value.binding_type }
				options={ [
					{
						value: 'app_password',
						label: __(
							'A specific application password (recommended)',
							'raqvio-agent-guardrails'
						),
					},
					{
						value: 'user',
						label: __(
							'Any request made by a dedicated WordPress user',
							'raqvio-agent-guardrails'
						),
					},
				] }
				onChange={ ( type ) =>
					onChange( {
						...value,
						binding_type: type,
						binding_ref: '',
					} )
				}
			/>
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __( 'Find user', 'raqvio-agent-guardrails' ) }
				value={ search }
				onChange={ setSearch }
			/>
			<SelectControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __( 'WordPress user', 'raqvio-agent-guardrails' ) }
				value={ value.wp_user_id ? String( value.wp_user_id ) : '' }
				options={ userOptions }
				onChange={ ( id ) =>
					onChange( {
						...value,
						wp_user_id: parseInt( id || '0', 10 ),
						binding_ref: '',
					} )
				}
				help={ __(
					'Tip: use a dedicated user with the “AI Agent (Raqvio Agent Guardrails)” role and only the capabilities the agent needs.',
					'raqvio-agent-guardrails'
				) }
			/>
			{ 'app_password' === value.binding_type &&
				value.wp_user_id > 0 &&
				passwords === null && <Loading /> }
			{ 'app_password' === value.binding_type &&
				value.wp_user_id > 0 &&
				passwords !== null &&
				( passwords.length === 0 ? (
					<Notice status="warning" isDismissible={ false }>
						{ __(
							'This user has no application passwords. Create one under Users → Profile → Application Passwords.',
							'raqvio-agent-guardrails'
						) }
					</Notice>
				) : (
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __(
							'Application password',
							'raqvio-agent-guardrails'
						) }
						value={ value.binding_ref }
						options={ [
							{
								value: '',
								label: __(
									'— Select —',
									'raqvio-agent-guardrails'
								),
							},
							...passwords.map( ( p ) => ( {
								value: p.uuid,
								label: p.name,
							} ) ),
						] }
						onChange={ ( uuid ) =>
							onChange( { ...value, binding_ref: uuid } )
						}
					/>
				) ) }
		</>
	);
}

function AgentEditor( { agent, onClose, onSaved } ) {
	const [ form, setForm ] = useState(
		agent || {
			name: '',
			description: '',
			binding_type: 'app_password',
			binding_ref: '',
			wp_user_id: 0,
			status: 'active',
			default_mode: 'deny',
		}
	);
	const [ error, setError ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const set = ( key ) => ( val ) => setForm( { ...form, [ key ]: val } );

	const save = async () => {
		setBusy( true );
		setError( null );
		const data = {
			name: form.name,
			description: form.description,
			status: form.status,
			default_mode: form.default_mode,
		};
		if ( ! form.built_in ) {
			Object.assign( data, {
				binding_type: form.binding_type,
				binding_ref: form.binding_ref,
				wp_user_id: form.wp_user_id,
			} );
		}
		try {
			const saved = agent
				? await api( `/agents/${ agent.id }`, { method: 'PUT', data } )
				: await api( '/agents', { method: 'POST', data } );
			onSaved( saved );
		} catch ( e ) {
			setError( e );
			setBusy( false );
		}
	};

	return (
		<Modal
			title={
				agent
					? __( 'Edit agent', 'raqvio-agent-guardrails' )
					: __( 'Add agent', 'raqvio-agent-guardrails' )
			}
			onRequestClose={ onClose }
			className="raqvio-ag-modal"
		>
			<ErrorNotice error={ error } />
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __( 'Name', 'raqvio-agent-guardrails' ) }
				value={ form.name }
				onChange={ set( 'name' ) }
			/>
			<TextareaControl
				__nextHasNoMarginBottom
				label={ __( 'Description', 'raqvio-agent-guardrails' ) }
				value={ form.description }
				onChange={ set( 'description' ) }
			/>
			{ form.built_in ? (
				<p className="description">
					{ __(
						'Built-in agent: governs AI features running inside WordPress through the AI Client.',
						'raqvio-agent-guardrails'
					) }
				</p>
			) : (
				<IdentityPicker
					value={ form }
					onChange={ ( v ) => setForm( { ...form, ...v } ) }
				/>
			) }
			<SelectControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __(
					'Abilities not listed in the matrix',
					'raqvio-agent-guardrails'
				) }
				value={ form.default_mode }
				options={ DEFAULT_MODE_OPTIONS }
				onChange={ set( 'default_mode' ) }
			/>
			<SelectControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __( 'Status', 'raqvio-agent-guardrails' ) }
				value={ form.status }
				options={ [
					{
						value: 'active',
						label: __( 'Active', 'raqvio-agent-guardrails' ),
					},
					{
						value: 'paused',
						label: __(
							'Paused (all actions denied)',
							'raqvio-agent-guardrails'
						),
					},
				] }
				onChange={ set( 'status' ) }
			/>
			<div className="raqvio-ag-modal__actions">
				<Button variant="tertiary" onClick={ onClose }>
					{ __( 'Cancel', 'raqvio-agent-guardrails' ) }
				</Button>
				<Button
					variant="primary"
					isBusy={ busy }
					disabled={ busy || ! form.name }
					onClick={ save }
				>
					{ __( 'Save agent', 'raqvio-agent-guardrails' ) }
				</Button>
			</div>
		</Modal>
	);
}

function Matrix( { agent } ) {
	const abilities = useSelect(
		( select ) => select( STORE ).getAbilities(),
		[]
	);
	const [ matrix, setMatrix ] = useState( null );
	const [ dirty, setDirty ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ saved, setSaved ] = useState( false );

	useEffect( () => {
		setMatrix( null );
		setDirty( {} );
		api( `/agents/${ agent.id }/matrix` )
			.then( setMatrix )
			.catch( setError );
	}, [ agent.id ] );

	const modes = useMemo( () => {
		const m = [
			{
				value: 'inherit',
				label: __( 'Default', 'raqvio-agent-guardrails' ),
			},
			{ value: 'allow', label: __( 'Allow', 'raqvio-agent-guardrails' ) },
			{ value: 'deny', label: __( 'Deny', 'raqvio-agent-guardrails' ) },
		];
		if ( config.isPro ) {
			m.push( {
				value: 'require_approval',
				label: __( 'Require approval', 'raqvio-agent-guardrails' ),
			} );
		}
		return m;
	}, [] );

	if ( ! abilities || ! matrix ) {
		return error ? <ErrorNotice error={ error } /> : <Loading />;
	}

	const current = { ...matrix, ...dirty };
	const defaultLabel = DEFAULT_MODE_OPTIONS.find(
		( o ) => o.value === agent.default_mode
	)?.label;

	const save = async () => {
		setBusy( true );
		setError( null );
		try {
			setMatrix(
				await api( `/agents/${ agent.id }/matrix`, {
					method: 'PUT',
					data: { matrix: dirty },
				} )
			);
			setDirty( {} );
			setSaved( true );
		} catch ( e ) {
			setError( e );
		}
		setBusy( false );
	};

	return (
		<>
			<p className="description">
				{ sprintf(
					/* translators: %s: default mode */ __(
						'“Default” follows the agent setting: %s',
						'raqvio-agent-guardrails'
					),
					defaultLabel
				) }
			</p>
			<ErrorNotice error={ error } />
			{ saved && ! Object.keys( dirty ).length && (
				<Notice status="success" onRemove={ () => setSaved( false ) }>
					{ __( 'Permissions saved.', 'raqvio-agent-guardrails' ) }
				</Notice>
			) }
			<div className="raqvio-ag-table-wrap">
				<table className="widefat striped">
					<thead>
						<tr>
							<th>
								{ __( 'Ability', 'raqvio-agent-guardrails' ) }
							</th>
							<th>{ __( 'Risk', 'raqvio-agent-guardrails' ) }</th>
							<th>
								{ __(
									'Permission',
									'raqvio-agent-guardrails'
								) }
							</th>
						</tr>
					</thead>
					<tbody>
						{ abilities
							.filter( ( a ) => a.governed )
							.map( ( a ) => (
								<tr key={ a.name }>
									<td>
										<code>{ a.name }</code>
										<br />
										<span className="description">
											{ a.label }
										</span>
									</td>
									<td>
										<RiskBadge risk={ a.risk } />
									</td>
									<td>
										<SelectControl
											__nextHasNoMarginBottom
											__next40pxDefaultSize
											hideLabelFromVision
											label={ sprintf(
												/* translators: %s: ability */ __(
													'Permission for %s',
													'raqvio-agent-guardrails'
												),
												a.name
											) }
											value={
												current[ a.name ] || 'inherit'
											}
											options={ modes }
											onChange={ ( mode ) =>
												setDirty( {
													...dirty,
													[ a.name ]: mode,
												} )
											}
										/>
									</td>
								</tr>
							) ) }
					</tbody>
				</table>
			</div>
			<p>
				<Button
					variant="primary"
					isBusy={ busy }
					disabled={ busy || ! Object.keys( dirty ).length }
					onClick={ save }
				>
					{ __( 'Save permissions', 'raqvio-agent-guardrails' ) }
				</Button>
			</p>
			{ ! config.isPro && (
				<Upsell id="matrix_approval">
					{ __(
						'Want a human to approve risky actions (refunds, deletes, big price changes) instead of a flat deny? Pro adds “Require approval”, policy rules and one-click rollback.',
						'raqvio-agent-guardrails'
					) }
				</Upsell>
			) }
		</>
	);
}

export default function Agents() {
	const agents = useSelect( ( select ) => select( STORE ).getAgents(), [] );
	const { refreshAgents } = useDispatch( STORE );
	const [ editing, setEditing ] = useState( undefined );
	const [ selected, setSelected ] = useState( null );
	const [ error, setError ] = useState( null );

	const current =
		agents && selected ? agents.find( ( a ) => a.id === selected ) : null;

	const remove = async ( agent ) => {
		if (
			// eslint-disable-next-line no-alert -- simple confirmation in wp-admin.
			! window.confirm(
				sprintf(
					/* translators: %s: agent name */ __(
						'Delete agent “%s”? Its calls will then be treated as an unknown agent.',
						'raqvio-agent-guardrails'
					),
					agent.name
				)
			)
		) {
			return;
		}
		try {
			await api( `/agents/${ agent.id }`, { method: 'DELETE' } );
			if ( selected === agent.id ) {
				setSelected( null );
			}
			refreshAgents();
		} catch ( e ) {
			setError( e );
		}
	};

	return (
		<>
			<PageHeader
				title={ __( 'Agents', 'raqvio-agent-guardrails' ) }
				actions={
					<Button
						variant="primary"
						onClick={ () => setEditing( null ) }
					>
						{ __( 'Add agent', 'raqvio-agent-guardrails' ) }
					</Button>
				}
			/>
			<p className="raqvio-ag-intro">
				{ __(
					'An agent is an AI client you govern: map an application password or a dedicated WordPress user to it, then choose what it may do. Calls from unmapped application passwords and MCP clients follow the unknown-agent defaults in Settings.',
					'raqvio-agent-guardrails'
				) }
			</p>
			<ErrorNotice error={ error } />

			{ ! agents ? (
				<Loading />
			) : (
				<div className="raqvio-ag-split">
					<div className="raqvio-ag-split__list">
						{ agents.map( ( agent ) => (
							<Card
								key={ agent.id }
								className={ `raqvio-ag-agent ${
									selected === agent.id ? 'is-selected' : ''
								}` }
							>
								<CardBody>
									<div className="raqvio-ag-agent__head">
										<strong>{ agent.name }</strong>
										{ agent.built_in && (
											<Badge>
												{ __(
													'Built-in',
													'raqvio-agent-guardrails'
												) }
											</Badge>
										) }
										<Badge
											tone={
												'active' === agent.status
													? 'good'
													: 'bad'
											}
										>
											{ 'active' === agent.status
												? __(
														'Active',
														'raqvio-agent-guardrails'
												  )
												: __(
														'Paused',
														'raqvio-agent-guardrails'
												  ) }
										</Badge>
									</div>
									<p className="description">
										{ agent.binding_label }
									</p>
									{ agent.description && (
										<p>{ agent.description }</p>
									) }
									<div className="raqvio-ag-agent__actions">
										<Button
											variant="secondary"
											size="compact"
											onClick={ () =>
												setSelected( agent.id )
											}
										>
											{ __(
												'Permissions',
												'raqvio-agent-guardrails'
											) }
										</Button>
										<Button
											variant="tertiary"
											size="compact"
											onClick={ () =>
												setEditing( agent )
											}
										>
											{ __(
												'Edit',
												'raqvio-agent-guardrails'
											) }
										</Button>
										{ ! agent.built_in && (
											<Button
												variant="tertiary"
												size="compact"
												isDestructive
												onClick={ () =>
													remove( agent )
												}
											>
												{ __(
													'Delete',
													'raqvio-agent-guardrails'
												) }
											</Button>
										) }
									</div>
								</CardBody>
							</Card>
						) ) }
					</div>
					<div className="raqvio-ag-split__detail">
						{ current ? (
							<Card>
								<CardHeader>
									<h2>
										{ sprintf(
											/* translators: %s: agent */ __(
												'Permissions: %s',
												'raqvio-agent-guardrails'
											),
											current.name
										) }
									</h2>
								</CardHeader>
								<CardBody>
									<Matrix agent={ current } />
								</CardBody>
							</Card>
						) : (
							<p className="description">
								{ __(
									'Select an agent to edit its per-ability permissions.',
									'raqvio-agent-guardrails'
								) }
							</p>
						) }
					</div>
				</div>
			) }

			{ editing !== undefined && (
				<AgentEditor
					agent={ editing }
					onClose={ () => setEditing( undefined ) }
					onSaved={ ( saved ) => {
						setEditing( undefined );
						setSelected( saved.id );
						refreshAgents();
					} }
				/>
			) }
		</>
	);
}
