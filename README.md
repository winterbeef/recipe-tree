# Recipe Tree

Turns a photo of a cookbook page into a "Cooking for Engineers" style table.

- `index.html`: the whole app. No build step.
- `worker/`: a Cloudflare Worker that sends the photos to Claude and returns the recipe as JSON.

## Deploy the Worker

1. In `worker/wrangler.toml`, set `ALLOWED_ORIGIN` to where `index.html` is hosted, scheme and host only.
2. From `worker/`:

   ```sh
   npx wrangler login
   npx wrangler deploy
   npx wrangler secret put ANTHROPIC_API_KEY
   npx wrangler secret put APP_TOKEN    # any long random string, e.g. from `openssl rand -hex 32`
   ```

3. In the app, open Settings and paste the Worker's address and the app token.

## Run locally

Put this in `worker/.dev.vars` (ignored by git):

```
ANTHROPIC_API_KEY=...
APP_TOKEN=dev
ALLOWED_ORIGIN=http://localhost:8000
```

Run `npx wrangler dev` in `worker/` and `python3 -m http.server 8000` in the root. The Worker address is then `http://localhost:8787`.
