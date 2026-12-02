# dgl-tidy

"Tidy with AI" for Doing Good Leeds listings. The editor's first step has a
button that sends the headline, summary and description here; Claude Haiku 5.5
fixes capitals, spelling, spacing and lists, and the site shows each
suggestion for the member to use or ignore. Nothing is saved by this Worker.

- URL: `https://dgl-tidy.martingfisher.workers.dev/tidy` (`/health` answers without a token).
- Auth: `Authorization: Bearer <TIDY_TOKEN>`. `TIDY_TOKEN` is a plain Worker secret;
  the site keeps the same value in the option `dgl_tidy_token` (not autoloaded)
  and the address in `dgl_tidy_url`. Either option empty switches the button off.
- Anthropic key: the Secrets Store's `anthropic_api_key`, bound as `ANTHROPIC`.
- Cost: about $0.0001 to $0.0003 a tidy (Haiku 5.5 at $0.10 / $0.50 per million
  tokens; a listing is a few hundred tokens each way).

## What stops a wrong change (`src/guard.ts`)

The model is told to change presentation only. Each field it returns is then
checked, and a field that fails keeps the member's own text ("held"):

- every number (dates, times, prices, phone numbers, postcodes), link and
  email or web address must be unchanged;
- the words must be the same words in the same order; a changed word must be a
  near miss (a letter or two, a swap of neighbouring letters), never a
  different word, an added word or a dropped one;
- Leeds, Yorkshire, every ward name and common Leeds place names are never
  re-spelt, nor is any word the member wrote with a capital mid-sentence;
- the text may not grow or shrink by more than about 15%.

Every spelling change comes back as `corrections` (`from`, `to`) and the editor
lists them under the suggestion. Held fields are logged (Workers Logs) with the
reason.

## Changing it

```
corepack pnpm install
corepack pnpm typecheck
node --experimental-strip-types --test src/guard.test.ts
npx wrangler@4 deploy
```

To change the token: generate a new one, `npx wrangler@4 secret put TIDY_TOKEN`
from a file, and set the same value in `dgl_tidy_token` on the site.
