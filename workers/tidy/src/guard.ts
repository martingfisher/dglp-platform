/**
 * Pure checks on what the model sends back. The prompt says "never change a
 * date, price, number or link"; these make sure, field by field. A field
 * that fails keeps the member's own text, so the worst a bad answer can do is
 * suggest nothing.
 */

export interface TidyInput {
	title: string;
	summary: string;
	body: string;
}

export const LIMITS = { title: 300, summary: 1500, body: 30000 } as const;

/** What is wrong with the request, or ''. */
export function inputProblem(raw: unknown): string {
	if (!raw || typeof raw !== 'object') return 'Expected a JSON object.';
	const r = raw as Record<string, unknown>;
	for (const key of ['title', 'summary', 'body'] as const) {
		if (typeof r[key] !== 'string') return `${key} must be text.`;
		if ((r[key] as string).length > LIMITS[key]) return `${key} is too long to tidy.`;
	}
	if (!(r.title as string).trim() && !(r.summary as string).trim() && !(r.body as string).trim()) return 'There is nothing to tidy.';
	return '';
}

/** The text a reader sees: tags out, entities decoded, spaces collapsed. */
export function visibleText(html: string): string {
	return html
		.replace(/<[^>]*>/g, ' ')
		.replace(/&nbsp;/g, ' ')
		.replace(/&amp;/g, '&')
		.replace(/&#0?39;|&apos;/g, "'")
		.replace(/&quot;/g, '"')
		.replace(/&lt;/g, '<')
		.replace(/&gt;/g, '>')
		.replace(/\s+/g, ' ')
		.trim();
}

/** Every run of digits, in order: dates, times, prices, phone numbers, postcodes. */
/**
 * Numbered points written by hand ("1. ", "2) ", "*3. ") are list markers,
 * which a tidy turns into a real numbered list: not facts to keep. They are
 * found at the start of a line or paragraph, or after a *, •, - or a full
 * stop and space, so a point numbered inside a paragraph counts too. "£5. "
 * is a price, not a marker.
 */
export function stripMarkers(html: string): string {
	return html.replace(/(^|\n|>|[*•]|\s[-–]\s?|[.!?:]\s)\s*\d{1,2}[.)](?=\s)/g, '$1 ');
}

export function digitRuns(text: string): string[] {
	return visibleText(stripMarkers(text)).match(/\d+/g) ?? [];
}

/** Every link target, sorted. */
export function hrefs(html: string): string[] {
	return [...html.matchAll(/href\s*=\s*["']([^"']+)["']/gi)].map((m) => m[1].trim()).sort();
}

/** Email addresses and web addresses written out in the text, lower-cased and sorted. */
export function addresses(text: string): string[] {
	const t = visibleText(text);
	const found = [...(t.match(/[\w.+-]+@[\w-]+(\.[\w-]+)+/g) ?? []), ...(t.match(/\b(?:https?:\/\/|www\.)[^\s<>"']+/gi) ?? [])];
	return found.map((s) => s.toLowerCase().replace(/[.,;:)]+$/, '')).sort();
}

const same = (a: string[], b: string[]) => a.length === b.length && a.every((v, i) => v === b[i]);

/** The words a reader sees, lower case, without punctuation or list markers. */
export function words(html: string): string[] {
	const unnumbered = stripMarkers(html);
	return (visibleText(unnumbered).toLowerCase().match(/[\p{L}\p{N}]+(?:['’][\p{L}]+)*/gu) ?? []).map((w) => w.replace(/’/g, "'"));
}

/** Edit distance between two words, where swapping two neighbouring letters counts once. */
export function distance(a: string, b: string): number {
	const d: number[][] = Array.from({ length: a.length + 1 }, (_, i) => Array.from({ length: b.length + 1 }, (_, j) => (i === 0 ? j : j === 0 ? i : 0)));
	for (let i = 1; i <= a.length; i++) {
		for (let j = 1; j <= b.length; j++) {
			const cost = a[i - 1] === b[j - 1] ? 0 : 1;
			d[i][j] = Math.min(d[i - 1][j] + 1, d[i][j - 1] + 1, d[i - 1][j - 1] + cost);
			if (i > 1 && j > 1 && a[i - 1] === b[j - 2] && a[i - 2] === b[j - 1]) d[i][j] = Math.min(d[i][j], d[i - 2][j - 2] + 1);
		}
	}
	return d[a.length][b.length];
}

/**
 * Whether one word is a fair spelling correction of another: a letter or
 * two, more only in a long word. "recieve" to "receive" is; "weekly" to
 * "monthly" is not. A number is never "corrected".
 */
export function closeSpelling(from: string, to: string): boolean {
	if (from === to) return true;
	if (/\d/.test(from) || /\d/.test(to)) return false;
	const longest = Math.max(from.length, to.length);
	const allowed = longest <= 4 ? 1 : longest <= 9 ? 2 : 3;
	return distance(from, to) <= allowed;
}

/**
 * Names that must never be "corrected", however close a guess looks: Leeds
 * to Leads is one letter. Leeds, Yorkshire, every word of every ward name,
 * and the places listings mention most.
 */
export const PROTECTED = new Set(['adel', 'aire', 'allerton', 'alwoodley', 'ardsley', 'armley', 'beeston', 'bradford', 'bramley', 'briggate', 'burmantofts', 'calderdale', 'calverley', 'chapel', 'chapeltown', 'cross', 'farnley', 'farsley', 'garforth', 'gates', 'gipton', 'guiseley', 'harehills', 'harewood', 'harrogate', 'headingley', 'headrow', 'hill', 'holbeck', 'hood', 'horsforth', 'hunslet', 'hyde', 'killingbeck', 'kippax', 'kirkgate', 'kirklees', 'kirkstall', 'leeds', 'little', 'london', 'lupton', 'meanwood', 'methley', 'middleton', 'moortown', 'morley', 'newsam', 'nhs', 'north', 'otley', 'park', 'pudsey', 'rawdon', 'richmond', 'riverside', 'robin', 'rothwell', 'roundhay', 'seacroft', 'south', 'stanningley', 'swillington', 'temple', 'val', 'wakefield', 'weetwood', 'wetherby', 'wharfedale', 'whinmoor', 'woodhouse', 'wortley', 'yeadon', 'york', 'yorkshire']);

/**
 * Words the member wrote with a capital in the middle of a sentence: names
 * of people, places and organisations. Not knowable in text written all in
 * capitals, which is why PROTECTED exists too.
 */
export function properNouns(html: string): Set<string> {
	const text = visibleText(html);
	const out = new Set<string>();
	for (const m of text.matchAll(/(?<![.!?]\s)(?<!^)\b([A-Z][a-z][\p{L}'’-]*)/gu)) {
		out.add(m[1].toLowerCase().replace(/’/g, "'"));
	}
	return out;
}

export interface WordCheck {
	ok: boolean;
	corrections: { from: string; to: string }[];
}

/**
 * The words must be the same words, in the same order, apart from spelling
 * corrections a few letters long. A word added, dropped, or swapped for a
 * different word fails: that is a change of meaning, not a tidy.
 */
export function checkWords(before: string, after: string): WordCheck {
	const a = words(before);
	const b = words(after);
	const corrections: { from: string; to: string }[] = [];

	if (a.length !== b.length) {
		// One word written as two, or two as one ("every one" / "everyone"),
		// is the only change in count a tidy makes; anything more is rewriting.
		if (Math.abs(a.length - b.length) > 2) return { ok: false, corrections };
		if (a.join('').replace(/'/g, '') !== b.join('').replace(/'/g, '')) return { ok: false, corrections };
		return { ok: true, corrections };
	}

	const names = properNouns(before);

	for (let i = 0; i < a.length; i++) {
		if (a[i] === b[i]) continue;
		if (!closeSpelling(a[i], b[i])) return { ok: false, corrections: [] };
		// Never re-spell a name, or turn a word into a name it is close to.
		if (PROTECTED.has(a[i]) || PROTECTED.has(b[i]) || names.has(a[i])) return { ok: false, corrections: [] };
		corrections.push({ from: a[i], to: b[i] });
	}

	// Each one is already a near miss; this only stops a wholesale re-spelling.
	return { ok: corrections.length <= Math.max(5, Math.ceil(a.length / 4)), corrections };
}

/**
 * Whether a suggested field still says the same things: the same numbers in
 * the same order, the same links and addresses, and not much longer or
 * shorter (tidying moves characters about, it does not write or cut).
 */
export function keepsFacts(before: string, after: string): boolean {
	return '' === whyHeld(before, after);
}

/** Why a suggestion cannot be offered, or '' when it can. */
export function whyHeld(before: string, after: string): string {
	if (!same(digitRuns(before), digitRuns(after))) return 'numbers';
	if (!same(hrefs(before), hrefs(after))) return 'links';
	if (!same(addresses(before), addresses(after))) return 'addresses';
	if (!checkWords(before, after).ok) return 'words';

	const b = visibleText(before).length;
	const a = visibleText(after).length;
	if (b === 0) return a === 0 ? '' : 'length';
	return a >= b * 0.85 - 10 && a <= b * 1.15 + 20 ? '' : 'length';
}

/** What is in a and not in b, counting repeats. */
function missing(a: string[], b: string[]): string[] {
	const left = [...b];
	const out: string[] = [];
	for (const x of a) {
		const i = left.indexOf(x);
		if (i >= 0) left.splice(i, 1);
		else out.push(x);
	}
	return out;
}

/** Word-by-word differences, by longest common run: removed, added, and the pairs that replaced each other. */
function wordChanges(a: string[], b: string[]): { removed: string[]; added: string[] } {
	const n = Math.min(a.length, 600);
	const m = Math.min(b.length, 600);
	const dp: number[][] = Array.from({ length: n + 1 }, () => new Array(m + 1).fill(0));
	for (let i = n - 1; i >= 0; i--) for (let j = m - 1; j >= 0; j--) dp[i][j] = a[i] === b[j] ? dp[i + 1][j + 1] + 1 : Math.max(dp[i + 1][j], dp[i][j + 1]);
	const removed: string[] = [];
	const added: string[] = [];
	let i = 0;
	let j = 0;
	while (i < n && j < m) {
		if (a[i] === b[j]) { i++; j++; }
		else if (dp[i + 1][j] >= dp[i][j + 1]) removed.push(a[i++]);
		else added.push(b[j++]);
	}
	while (i < n) removed.push(a[i++]);
	while (j < m) added.push(b[j++]);
	return { removed, added };
}

/**
 * In plain words, what a held suggestion changed that the checks would not
 * let through: shown to the person beside a "Use anyway" button, and sent
 * back to the model for its second try.
 */
export function differences(before: string, after: string): string[] {
	const out: string[] = [];
	const list = (xs: string[]) => xs.slice(0, 6).join(', ') + (xs.length > 6 ? ' and more' : '');

	const nb = digitRuns(before);
	const na = digitRuns(after);
	const goneN = missing(nb, na);
	const newN = missing(na, nb);
	if (goneN.length) out.push(`Numbers taken out: ${list(goneN)}`);
	if (newN.length) out.push(`Numbers put in: ${list(newN)}`);
	if (!goneN.length && !newN.length && !same(nb, na)) out.push('Numbers moved to a different order');

	const goneL = missing(hrefs(before), hrefs(after));
	const newL = missing(hrefs(after), hrefs(before));
	if (goneL.length) out.push(`Links taken out: ${list(goneL)}`);
	if (newL.length) out.push(`Links put in: ${list(newL)}`);

	const goneA = missing(addresses(before), addresses(after));
	const newA = missing(addresses(after), addresses(before));
	if (goneA.length) out.push(`Email or web addresses taken out: ${list(goneA)}`);
	if (newA.length) out.push(`Email or web addresses put in: ${list(newA)}`);

	if (!checkWords(before, after).ok) {
		const { removed, added } = wordChanges(words(before), words(after));
		const names = properNouns(before);
		const swaps: string[] = [];
		const gone: string[] = [];
		const extra = [...added];
		for (const r of removed) {
			const k = extra.findIndex((x) => closeSpelling(r, x));
			if (k >= 0 && !(PROTECTED.has(r) || PROTECTED.has(extra[k]) || names.has(r))) {
				extra.splice(k, 1);
				continue;
			}
			if (k >= 0) {
				swaps.push(`${r} → ${extra[k]}`);
				extra.splice(k, 1);
			} else gone.push(r);
		}
		if (swaps.length) out.push(`Names changed: ${list(swaps)}`);
		if (gone.length) out.push(`Words taken out: ${list(gone)}`);
		if (extra.length) out.push(`Words put in: ${list(extra)}`);
		if (!swaps.length && !gone.length && !extra.length) out.push('A lot of words were re-spelt');
	}

	const b = visibleText(before).length;
	const a = visibleText(after).length;
	if (b > 0 && !(a >= b * 0.85 - 10 && a <= b * 1.15 + 20)) out.push(a > b ? 'Much longer than what was written' : 'Much shorter than what was written');

	return out;
}

export interface Suggestion {
	value: string;
	changed: boolean;
	held: boolean;
	corrections: { from: string; to: string }[];
	/** Why it was held, for the logs: numbers, links, addresses, words or length. */
	reason?: string;
	/** A held field: the model's text, and what in it the checks would not pass. */
	suggested?: string;
	differences?: string[];
}

/**
 * The model's field against the member's: changed only when the visible
 * text or the structure differs, held back (and the member's text kept)
 * when a fact moved.
 */
export function judge(before: string, after: unknown): Suggestion {
	const none = { corrections: [] as { from: string; to: string }[] };
	if (typeof after !== 'string' || !after.trim()) return { value: before, changed: false, held: false, ...none };
	if (after.trim() === before.trim()) return { value: before, changed: false, held: false, ...none };
	const why = whyHeld(before, after);
	if (why) return { value: before, changed: false, held: true, ...none, reason: why, suggested: after.trim(), differences: differences(before, after) };
	return { value: after.trim(), changed: true, held: false, corrections: checkWords(before, after).corrections };
}
