import { __, sprintf } from '@wordpress/i18n';
import { Button, Notice, Spinner } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { api, config } from '../api';

export const RISK_LABELS = {
	read: __( 'Read', 'raqvio-agent-guardrails' ),
	write: __( 'Write', 'raqvio-agent-guardrails' ),
	financial: __( 'Financial', 'raqvio-agent-guardrails' ),
	destructive: __( 'Destructive', 'raqvio-agent-guardrails' ),
};

export const DECISION_LABELS = {
	allow: __( 'Allowed', 'raqvio-agent-guardrails' ),
	deny: __( 'Denied', 'raqvio-agent-guardrails' ),
	require_approval: __( 'Needs approval', 'raqvio-agent-guardrails' ),
};

export function Badge( { tone = 'neutral', children } ) {
	return (
		<span className={ `raqvio-ag-badge raqvio-ag-badge--${ tone }` }>
			{ children }
		</span>
	);
}

export function RiskBadge( { risk } ) {
	const tones = {
		read: 'good',
		write: 'info',
		financial: 'warn',
		destructive: 'bad',
	};
	return (
		<Badge tone={ tones[ risk ] || 'neutral' }>
			{ RISK_LABELS[ risk ] || risk }
		</Badge>
	);
}

export function DecisionBadge( { decision } ) {
	const tones = { allow: 'good', deny: 'bad', require_approval: 'warn' };
	return (
		<Badge tone={ tones[ decision ] || 'neutral' }>
			{ DECISION_LABELS[ decision ] || decision }
		</Badge>
	);
}

export function StatusBadge( { status } ) {
	const tones = {
		success: 'good',
		pass: 'good',
		blocked: 'bad',
		fail: 'bad',
		error: 'bad',
		permission_denied: 'bad',
		pending_approval: 'warn',
		pending: 'warn',
		approved: 'info',
		executed: 'good',
		rejected: 'bad',
		expired: 'neutral',
		failed: 'bad',
		partial: 'warn',
		warn: 'warn',
		incomplete: 'warn',
		info: 'neutral',
	};
	return (
		<Badge tone={ tones[ status ] || 'neutral' }>
			{ status.replace( /_/g, ' ' ) }
		</Badge>
	);
}

export function Loading() {
	return (
		<div className="raqvio-ag-loading">
			<Spinner />
		</div>
	);
}

export function ErrorNotice( { error } ) {
	if ( ! error ) {
		return null;
	}
	return (
		<Notice status="error" isDismissible={ false }>
			{ error.message || String( error ) }
		</Notice>
	);
}

/**
 * The Raqvio Agent Guardrails mark: shield outline, storefront awning (accent) and doorway.
 */
export function Logo() {
	return (
		<svg
			className="raqvio-ag-logo"
			viewBox="0 0 40 40"
			fill="none"
			aria-hidden="true"
			focusable="false"
		>
			<path
				d="M20 3 L33 7.5 V19 C33 27.5 27.5 34 20 37 C12.5 34 7 27.5 7 19 V7.5 Z"
				stroke="currentColor"
				strokeWidth="2.2"
				strokeLinejoin="round"
			/>
			<path
				d="M12 13 H28 V16 a2.667 2.667 0 0 1 -5.333 0 a2.667 2.667 0 0 1 -5.333 0 a2.667 2.667 0 0 1 -5.333 0 Z"
				fill="#2f6bff"
			/>
			<path d="M17 30 V22 a3 3 0 0 1 6 0 V30 Z" fill="currentColor" />
		</svg>
	);
}

/**
 * Page chrome: title + in-app navigation mirroring the submenu.
 *
 * @param {Object}  props         Props.
 * @param {string}  props.title   Page title.
 * @param {Element} props.actions Header actions.
 */
export function PageHeader( { title, actions } ) {
	const current = new URLSearchParams( window.location.search ).get( 'page' );
	return (
		<>
			<div className="raqvio-ag-header">
				<h1 className="wp-heading-inline raqvio-ag-header__title">
					<Logo />
					{ title }
				</h1>
				{ actions && (
					<div className="raqvio-ag-header__actions">{ actions }</div>
				) }
			</div>
			<nav
				className="raqvio-ag-nav"
				aria-label={ __(
					'Raqvio Agent Guardrails sections',
					'raqvio-agent-guardrails'
				) }
			>
				{ ( config.pages || [] ).map( ( p ) => (
					<a
						key={ p.slug }
						href={ `${ config.adminUrl }admin.php?page=${ p.slug }` }
						className={ p.slug === current ? 'is-active' : '' }
						aria-current={ p.slug === current ? 'page' : undefined }
					>
						{ p.title }
					</a>
				) ) }
			</nav>
			{ ! config.enforced && config.apiReady && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'Audit-only mode: this WordPress version can log agent actions but cannot block them. Update to WordPress 7.1+ to enforce policies.',
						'raqvio-agent-guardrails'
					) }
				</Notice>
			) }
		</>
	);
}

/**
 * Modest, dismissible, contextual upsell. Hidden for Pro/paying users.
 *
 * @param {Object}  props          Props.
 * @param {string}  props.id       Dismissal id.
 * @param {Element} props.children Message.
 */
export function Upsell( { id, children } ) {
	const [ hidden, setHidden ] = useState(
		( config.dismissed || [] ).includes( id )
	);
	if ( ! config.showUpsell || hidden ) {
		return null;
	}
	const dismiss = () => {
		setHidden( true );
		api( '/notices/dismiss', { method: 'POST', data: { id } } ).catch(
			() => {}
		);
	};
	return (
		<Notice status="info" onRemove={ dismiss } className="raqvio-ag-upsell">
			{ children }{ ' ' }
			<a href={ config.upgradeUrl }>
				{ __(
					'See Raqvio Agent Guardrails Pro',
					'raqvio-agent-guardrails'
				) }
			</a>
		</Notice>
	);
}

export function Pagination( { page, totalPages, onChange } ) {
	if ( totalPages <= 1 ) {
		return null;
	}
	return (
		<div className="raqvio-ag-pagination">
			<Button
				variant="secondary"
				size="compact"
				disabled={ page <= 1 }
				onClick={ () => onChange( page - 1 ) }
			>
				{ __( 'Previous', 'raqvio-agent-guardrails' ) }
			</Button>
			<span>
				{ sprintf(
					/* translators: 1: current page, 2: total pages */
					__( 'Page %1$d of %2$d', 'raqvio-agent-guardrails' ),
					page,
					totalPages
				) }
			</span>
			<Button
				variant="secondary"
				size="compact"
				disabled={ page >= totalPages }
				onClick={ () => onChange( page + 1 ) }
			>
				{ __( 'Next', 'raqvio-agent-guardrails' ) }
			</Button>
		</div>
	);
}

export function formatDate( iso ) {
	if ( ! iso ) {
		return '—';
	}
	try {
		return new Date( iso ).toLocaleString();
	} catch ( e ) {
		return iso;
	}
}
