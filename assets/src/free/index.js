/**
 * Raqvio Agent Guardrails admin app (free).
 *
 * Pro registers extra pages and panels through @wordpress/hooks filters:
 * raqvio-ag.pages, raqvio-ag.auditFilters, raqvio-ag.auditEntryActions,
 * raqvio-ag.auditHeaderActions, raqvio-ag.readinessPanels,
 * raqvio-ag.settingsFields, raqvio-ag.dashboardCards.
 */
import domReady from '@wordpress/dom-ready';
import { createRoot } from '@wordpress/element';
import { applyFilters } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';
import './store';
import './admin.scss';
import Dashboard from './pages/Dashboard';
import Abilities from './pages/Abilities';
import Agents from './pages/Agents';
import AuditLog from './pages/AuditLog';
import Readiness from './pages/Readiness';
import Settings from './pages/Settings';

const BASE_PAGES = {
	dashboard: Dashboard,
	abilities: Abilities,
	agents: Agents,
	audit: AuditLog,
	readiness: Readiness,
	settings: Settings,
};

domReady( () => {
	const root = document.getElementById( 'raqvio-ag-root' );
	if ( ! root ) {
		return;
	}
	const pages = applyFilters( 'raqvio-ag.pages', { ...BASE_PAGES } );
	const Page = pages[ root.dataset.page ];
	createRoot( root ).render(
		Page ? (
			<Page />
		) : (
			<p>{ __( 'Page not found.', 'raqvio-agent-guardrails' ) }</p>
		)
	);
} );
