import { test } from 'node:test';
import assert from 'node:assert/strict';
import { checkWords, differences, digitRuns, hrefs, inputProblem, judge, keepsFacts } from './guard.ts';

test('a request needs three text fields within limits', () => {
	assert.equal(inputProblem({ title: 'A', summary: 'B', body: '<p>C</p>' }), '');
	assert.match(inputProblem({ title: 'A', summary: 2, body: '' }), /summary/);
	assert.match(inputProblem({ title: 'x'.repeat(301), summary: '', body: '' }), /too long/);
	assert.match(inputProblem({ title: ' ', summary: '', body: '' }), /nothing/);
	assert.match(inputProblem(null), /JSON/);
});

test('capitals fixed, facts kept: suggested', () => {
	const s = judge('FREE COFFEE MORNING ON 12 MARCH AT 10AM', 'Free coffee morning on 12 March at 10am');
	assert.deepEqual(s, { value: 'Free coffee morning on 12 March at 10am', changed: true, held: false, corrections: [] });
});

test('a changed date is held back and the member text kept', () => {
	const s = judge('Meet on 12 March', 'Meet on 13 March');
	assert.equal(s.held, true);
	assert.equal(s.value, 'Meet on 12 March');
});

test('a dropped or changed link is held back', () => {
	assert.equal(keepsFacts('<p>See <a href="https://a.org">here</a></p>', '<p>See here</p>'), false);
	assert.equal(keepsFacts('<p>Email info@val.org.uk</p>', '<p>Email Info@VAL.org.uk</p>'), true);
	assert.equal(keepsFacts('<p>Email info@val.org.uk</p>', '<p>Email us</p>'), false);
});

test('rewriting at length is held back', () => {
	assert.equal(keepsFacts('Short note.', 'A much longer note that the model decided to write in its own words instead.'), false);
});

test('a numbered list may become a real list', () => {
	assert.deepEqual(digitRuns('<p>1. Bring ID</p><p>2. Arrive at 9</p>'), digitRuns('<ol><li>Bring ID</li><li>Arrive at 9</li></ol>'));
	assert.equal(keepsFacts('<p>1. Bring ID</p><p>2. Arrive at 9</p>', '<ol><li>Bring ID</li><li>Arrive at 9</li></ol>'), true);
});

test('unchanged text is not a suggestion', () => {
	assert.deepEqual(judge('Already fine.', 'Already fine.'), { value: 'Already fine.', changed: false, held: false, corrections: [] });
	assert.deepEqual(judge('Already fine.', ''), { value: 'Already fine.', changed: false, held: false, corrections: [] });
	assert.deepEqual(hrefs('<a href="b">x</a><a href=\'a\'>y</a>'), ['a', 'b']);
});

test('a misspelling corrected a few letters is allowed, and listed', () => {
	const c = checkWords('Please recieve your certificat at the centre', 'Please receive your certificate at the centre');
	assert.equal(c.ok, true);
	assert.deepEqual(c.corrections, [{ from: 'recieve', to: 'receive' }, { from: 'certificat', to: 'certificate' }]);
});

test('a different word is not a spelling correction', () => {
	assert.equal(checkWords('The group meets weekly', 'The group meets monthly').ok, false);
	assert.equal(checkWords('Open to adults', 'Open to all').ok, false);
	assert.equal(judge('Open to adults only', 'Open to all only').held, true);
});

test('a word added or dropped is held back', () => {
	assert.equal(checkWords('Bring a packed lunch', 'Please bring a packed lunch').ok, false);
	assert.equal(checkWords('Bring a packed lunch', 'Bring lunch').ok, false);
});

test('capitals and spacing are not word changes', () => {
	const c = checkWords('JOIN US AT ARMLEY LIBRARY  with other carers.organised by carers leeds', 'Join us at Armley Library with other carers. Organised by Carers Leeds');
	assert.deepEqual(c, { ok: true, corrections: [] });
});

test('Leeds is never turned into Leads, nor a ward into a near word', () => {
	assert.equal(checkWords('Welcome to LEEDS', 'Welcome to Leads').ok, false);
	assert.equal(checkWords('volunteer in leads', 'volunteer in Leeds').ok, false);
	assert.equal(checkWords('Meet in ARMLEY', 'Meet in Armey').ok, false);
	assert.equal(checkWords('Meet in ARMLEY', 'Meet in Armley').ok, true);
});

test('a name written with a capital is never re-spelt', () => {
	assert.equal(checkWords('Talk by Jon Smyth on Tuesday', 'Talk by John Smith on Tuesday').ok, false);
	assert.equal(checkWords('Run by Hollybush Trust', 'Run by Hollybrush Trust').ok, false);
});

test('WhatsApp-style asterisks becoming bold are not a word change', () => {
	const c = checkWords('<p>*FREE* entry for *all carers*</p>', '<p><strong>Free</strong> entry for <strong>all carers</strong></p>');
	assert.deepEqual(c, { ok: true, corrections: [] });
	assert.equal(keepsFacts('<p>*FREE* entry for *all carers*</p>', '<p><strong>Free</strong> entry for <strong>all carers</strong></p>'), true);
});

test('points numbered inside a paragraph may become a list', () => {
	const before = '<p>Benefits *1. RSV VACCINE* protects babies. *2. FLU VACCINE* protects adults 75 &amp; over.</p>';
	const after = '<p>Benefits:</p><ol><li><strong>RSV vaccine</strong> protects babies.</li><li><strong>Flu vaccine</strong> protects adults 75 &amp; over.</li></ol>';
	assert.deepEqual(digitRuns(before), ['75']);
	assert.equal(keepsFacts(before, after), true);
});

test('a price before a full stop is not a list marker', () => {
	assert.deepEqual(digitRuns('<p>Tickets cost £5. Doors open at 7.</p>'), ['5', '7']);
	assert.equal(keepsFacts('<p>Tickets cost £5. Doors open at 7.</p>', '<p>Tickets cost £6. Doors open at 7.</p>'), false);
});

test('a held field says what changed, in plain words', () => {
	const s = judge('<p>Meet on 12 March 2026 for adults</p>', '<p>Meet on 12 March 2027 for all</p>');
	assert.equal(s.held, true);
	assert.equal(s.value, '<p>Meet on 12 March 2026 for adults</p>');
	assert.equal(s.suggested, '<p>Meet on 12 March 2027 for all</p>');
	assert.ok(s.differences?.some((d) => d.includes('2026')));
	assert.ok(s.differences?.some((d) => d.includes('2027')));
	assert.ok(differences('Open to adults', 'Open to all').some((d) => d.includes('adults')));
	assert.ok(differences('Welcome to LEEDS', 'Welcome to Leads').some((d) => d.includes('leeds → leads')));
});
