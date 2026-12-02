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

async function tidy(env: Env, input: TidyInput) {
	const client = new Anthropic({ apiKey: await env.ANTHROPIC.get(), baseURL: 'https://api.anthropic.com', maxRetries: 1, timeout: 50_000 });

	const res = await client.messages.create({
		model: MODEL,
		max_tokens: 16000,
		system: [{ type: 'text', text: SYSTEM_PROMPT, cache_control: { type: 'ephemeral' } }],
		messages: [
			{
				role: 'user',
				content: `<headline>${input.title}</headline>\n<summary>${input.summary}</summary>\n<description>${input.body}</description>`,
			},
		],
		output_config: { effort: 'low', format: { type: 'json_schema', schema: TIDY_SCHEMA as unknown as Record<string, unknown> } },
	} as never);

	const r = res as unknown as { stop_reason: string; content: { type: string; text?: string }[]; usage: { input_tokens: number; output_tokens: number } };

	if (r.stop_reason !== 'end_turn') {
		return { ok: false as const, error: r.stop_reason === 'refusal' ? 'This text could not be tidied automatically.' : 'The tidy did not finish. Try again.' };
	}

	const text = r.content.find((b) => b.type === 'text')?.text ?? '';
	let out: Record<string, unknown>;
	try {
		out = JSON.parse(text);
	} catch {
		return { ok: false as const, error: 'The tidy came back unreadable. Try again.' };
	}

	const fields = {
		title: judge(input.title, out.title),
		summary: judge(input.summary, out.summary),
		body: judge(input.body, out.body),
	};

	for (const [key, f] of Object.entries(fields)) {
		if (f.held) console.log(JSON.stringify({ held: key, reason: f.reason, before: (input as unknown as Record<string, string>)[key].slice(0, 300), after: String(out[key] ?? '').slice(0, 300) }));
	}

	return {
		ok: true as const,
		fields,
		notes: Array.isArray(out.notes) ? out.notes.filter((n): n is string => typeof n === 'string').slice(0, 10) : [],
		usage: { input: r.usage.input_tokens, output: r.usage.output_tokens },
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
