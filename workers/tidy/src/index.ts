/**
 * dgl-tidy: tidies the headline, summary and description of a Doing Good
 * Leeds listing with Claude Haiku. The site calls POST /tidy with a bearer
 * token; the Anthropic key stays here, in the Secrets Store, never in
 * WordPress. Nothing is saved: the site shows the suggestions to the member,
 * who chooses what to use.
 */
import Anthropic from '@anthropic-ai/sdk';
import { SYSTEM_PROMPT, TIDY_SCHEMA } from './prompt';
import { inputProblem, judge, type TidyInput } from './guard';

export interface Env {
	ANTHROPIC: { get(): Promise<string> };
	TIDY_TOKEN: string;
}

const MODEL = 'claude-haiku-5-5';

const json = (body: unknown, status = 200) =>
	new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' } });

/** Constant-time comparison of two strings. */
function sameSecret(a: string, b: string): boolean {
	if (!a || !b || a.length !== b.length) return false;
	let diff = 0;
	for (let i = 0; i < a.length; i++) diff |= a.charCodeAt(i) ^ b.charCodeAt(i);
	return diff === 0;
}

type Turn = { role: 'user' | 'assistant'; content: string };

const LABELS: Record<string, string> = { title: 'headline', summary: 'summary', body: 'description' };

async function ask(client: Anthropic, messages: Turn[]) {
	const res = await client.messages.create({
		model: MODEL,
		max_tokens: 16000,
		system: [{ type: 'text', text: SYSTEM_PROMPT, cache_control: { type: 'ephemeral' } }],
		messages,
		output_config: { effort: 'low', format: { type: 'json_schema', schema: TIDY_SCHEMA as unknown as Record<string, unknown> } },
	} as never);

	const r = res as unknown as { stop_reason: string; content: { type: string; text?: string }[]; usage: { input_tokens: number; output_tokens: number } };

	if (r.stop_reason !== 'end_turn') {
		return { error: r.stop_reason === 'refusal' ? 'This text could not be tidied automatically.' : 'The tidy did not finish. Try again.' };
	}

	const text = r.content.find((b) => b.type === 'text')?.text ?? '';
	try {
		return { out: JSON.parse(text) as Record<string, unknown>, text, usage: r.usage };
	} catch {
		return { error: 'The tidy came back unreadable. Try again.' };
	}
}

async function tidy(env: Env, input: TidyInput) {
	const client = new Anthropic({ apiKey: await env.ANTHROPIC.get(), baseURL: 'https://api.anthropic.com', maxRetries: 1, timeout: 45_000 });
	const keys = ['title', 'summary', 'body'] as const;
	const first: Turn = { role: 'user', content: `<headline>${input.title}</headline>\n<summary>${input.summary}</summary>\n<description>${input.body}</description>` };

	const one = await ask(client, [first]);
	if ('error' in one) return { ok: false as const, error: one.error };

	const fields = Object.fromEntries(keys.map((k) => [k, judge(input[k], one.out[k])])) as Record<(typeof keys)[number], ReturnType<typeof judge>>;
	let notes = one.out.notes;
	const usage = { input: one.usage.input_tokens, output: one.usage.output_tokens, tries: 1 };

	/*
	 * A field the checks held back gets one more try: the model is told
	 * exactly what it changed that it must not, and its answer is checked
	 * again. A field that passes the second time is offered as normal.
	 */
	const held = keys.filter((k) => fields[k].held);

	if (held.length) {
		const problems = held.map((k) => `In the ${LABELS[k]}: ${(fields[k].differences ?? []).join('; ')}.`).join('\n');
		const two = await ask(client, [
			first,
			{ role: 'assistant', content: one.text },
			{
				role: 'user',
				content: `Some of those changes are not allowed, because they change what the text says:\n${problems}\nReturn all three fields again. Put back every number, link, email address and word exactly as it was written, apart from spelling corrections of a letter or two and capitals. Numbered points may become a numbered list. Keep your other corrections.`,
			},
		]);

		if (!('error' in two)) {
			usage.input += two.usage.input_tokens;
			usage.output += two.usage.output_tokens;
			usage.tries = 2;

			for (const k of held) {
				const again = judge(input[k], two.out[k]);
				// The second try replaces the first, passed or not: if still
				// held, its differences are the ones the person sees.
				fields[k] = again;
			}

			notes = two.out.notes ?? notes;
		}
	}

	for (const k of keys) {
		if (fields[k].held) console.log(JSON.stringify({ held: k, reason: fields[k].reason, differences: fields[k].differences, before: input[k].slice(0, 300) }));
	}

	return {
		ok: true as const,
		fields,
		notes: Array.isArray(notes) ? notes.filter((n): n is string => typeof n === 'string').slice(0, 10) : [],
		usage,
	};
}

export default {
	async fetch(request: Request, env: Env): Promise<Response> {
		const url = new URL(request.url);

		if (url.pathname === '/health') return json({ ok: true, model: MODEL });
		if (url.pathname !== '/tidy') return json({ ok: false, error: 'Not found.' }, 404);
		if (request.method !== 'POST') return json({ ok: false, error: 'Use POST.' }, 405);

		const auth = request.headers.get('Authorization') ?? '';
		const token = auth.startsWith('Bearer ') ? auth.slice(7).trim() : '';
		if (!sameSecret(token, env.TIDY_TOKEN ?? '')) return json({ ok: false, error: 'Not allowed.' }, 401);

		let raw: unknown;
		try {
			raw = await request.json();
		} catch {
			return json({ ok: false, error: 'Expected JSON.' }, 400);
		}

		const problem = inputProblem(raw);
		if (problem) return json({ ok: false, error: problem }, 400);

		const input = raw as TidyInput;

		try {
			const result = await tidy(env, { title: input.title, summary: input.summary, body: input.body });
			return json(result, result.ok ? 200 : 502);
		} catch (e) {
			console.error('tidy failed', e instanceof Error ? e.message : e);
			return json({ ok: false, error: 'The tidy service is busy. Try again in a minute.' }, 502);
		}
	},
};
