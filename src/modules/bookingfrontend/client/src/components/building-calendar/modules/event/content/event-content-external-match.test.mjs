// Unit tests for the text of a Banedagboka match tile (part of GH issue 1583): its tooltip and its name for a screen
// reader, which for a match in the lane «Bane (Banedagboka)» also say the lane and the court.
// Run: yarn test:unit
import {test} from 'node:test';
import assert from 'node:assert/strict';
import {stubs} from '../../../../../test/client-modules.mjs';
import {createElement} from 'react';
import {renderToStaticMarkup} from 'react-dom/server';

const TEXTS = {
	external_match_label: 'Kamp (Banedagboka)', external_match_source: 'Kilde: Banedagboka', external_match_lane: 'Bane (Banedagboka)',
};
stubs['@/app/i18n/ClientTranslationProvider'] = `const texts = ${JSON.stringify(TEXTS)}; export const useTrans = () => key => texts[key.split('.')[1]];`;
stubs['@digdir/designsystemet-react'] = `
	import {createElement} from 'react';
	export const Tooltip = ({content, children}) => createElement('div', {title: content}, children);`;
stubs['./canvas-event-content'] = 'export default () => null;';
const {default: EventContentExternalMatch} = await import('@/components/building-calendar/modules/event/content/event-content-external-match');

const SOURCE = {id: 'bdb-1', from_: '2026-12-03T12:00:00', to_: '2026-12-03T13:00:00', home_team: 'Heim', away_team: 'Borte', tournament: 'Serie', resources: []};
const texts = (source, list = false) => {
	const html = renderToStaticMarkup(createElement(EventContentExternalMatch, {eventInfo: {event: {extendedProps: {source: {...SOURCE, ...source}}}}, list}));
	return {tooltip: /title="([^"]*)"/.exec(html)[1], aria: /aria-label="([^"]*)"/.exec(html)?.[1]};
};

test('a match on a resource says neither the lane nor a court', () => {
	assert.deepEqual(texts({}), {
		tooltip: 'Heim – Borte · 12:00 – 13:00 · Serie · Kilde: Banedagboka',
		aria: 'Heim – Borte, 12:00 – 13:00, Kamp (Banedagboka)',
	});
	assert.equal(texts({}, true).tooltip, 'Serie · Kilde: Banedagboka');
});

test('a match in the lane says the lane and the court', () => {
	assert.deepEqual(texts({lane: true, place_name: 'Bane 2'}), {
		tooltip: 'Heim – Borte · 12:00 – 13:00 · Bane (Banedagboka): Bane 2 · Serie · Kilde: Banedagboka',
		aria: 'Heim – Borte, 12:00 – 13:00, Kamp (Banedagboka), Bane (Banedagboka): Bane 2',
	});
	assert.equal(texts({lane: true, place_name: 'Bane 2'}, true).tooltip, 'Bane (Banedagboka): Bane 2 · Serie · Kilde: Banedagboka');
});

test('a match in the lane without a court name says the lane alone', () => {
	assert.equal(texts({lane: true, place_name: ''}).aria, 'Heim – Borte, 12:00 – 13:00, Kamp (Banedagboka), Bane (Banedagboka)');
});
