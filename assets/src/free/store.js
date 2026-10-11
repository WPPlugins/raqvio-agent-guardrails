/**
 * Shared data store (`raqvio-ag/admin`) for data used across screens:
 * abilities inventory, agents and settings.
 */
import { createReduxStore, register } from '@wordpress/data';
import { api } from './api';
import { STORE } from './constants';

const DEFAULT_STATE = {
	abilities: null,
	agents: null,
	settings: null,
};

const actions = {
	setAbilities( abilities ) {
		return { type: 'SET_ABILITIES', abilities };
	},
	setAgents( agents ) {
		return { type: 'SET_AGENTS', agents };
	},
	setSettings( settings ) {
		return { type: 'SET_SETTINGS', settings };
	},
	refreshAbilities:
		( refresh = false ) =>
		async ( { dispatch } ) => {
			const abilities = await api( '/abilities', {
				query: refresh ? { refresh: 1 } : {},
			} );
			dispatch.setAbilities( abilities );
			return abilities;
		},
	refreshAgents:
		() =>
		async ( { dispatch } ) => {
			const res = await api( '/agents' );
			dispatch.setAgents( res.agents );
			return res.agents;
		},
	saveSettings:
		( values ) =>
		async ( { dispatch } ) => {
			const settings = await api( '/settings', {
				method: 'POST',
				data: values,
			} );
			dispatch.setSettings( settings );
			return settings;
		},
	setKillSwitch:
		( enabled, durationMins = 0 ) =>
		async ( { dispatch } ) => {
			const settings = await api( '/kill-switch', {
				method: 'POST',
				data: { enabled, duration_mins: durationMins },
			} );
			dispatch.setSettings( settings );
			return settings;
		},
};

function reducer( state = DEFAULT_STATE, action ) {
	switch ( action.type ) {
		case 'SET_ABILITIES':
			return { ...state, abilities: action.abilities };
		case 'SET_AGENTS':
			return { ...state, agents: action.agents };
		case 'SET_SETTINGS':
			return { ...state, settings: action.settings };
	}
	return state;
}

const selectors = {
	getAbilities: ( state ) => state.abilities,
	getAgents: ( state ) => state.agents,
	getSettings: ( state ) => state.settings,
};

const resolvers = {
	getAbilities:
		() =>
		async ( { dispatch } ) => {
			dispatch.setAbilities( await api( '/abilities' ) );
		},
	getAgents:
		() =>
		async ( { dispatch } ) => {
			const res = await api( '/agents' );
			dispatch.setAgents( res.agents );
		},
	getSettings:
		() =>
		async ( { dispatch } ) => {
			dispatch.setSettings( await api( '/settings' ) );
		},
};

export { STORE };

export const store = createReduxStore( STORE, {
	reducer,
	actions,
	selectors,
	resolvers,
} );

register( store );
