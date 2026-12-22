# AI Themes

AI Themes let guests transform a captured photo or collage into a predefined style (for example *Western*, *Space*, or event-specific outfits) right on the result screen. Processing runs asynchronously in a background worker (`bin/ai-worker.php`), so the kiosk stays responsive and guests can always keep the original photo.

Generated results are registered as normal gallery images (`data/images/`, `data/thumbs/`, and the gallery database), so QR code, print, e-mail, and gallery features work without changes.

---

## Configuration (`Admin -> AI`)

Open **Admin Panel -> AI** (directly after *Magic Greenscreen*) to configure the feature centrally:

| Setting | Description |
| :--- | :--- |
| `enabled` | Master switch for AI Themes (event-scoped, saved per Layout Theme). |
| `enable_picture` | Shows the AI button on single photo results (default: enabled, event-scoped). |
| `enable_collage` | Shows the AI button on collage results (default: disabled, event-scoped). |
| `apply_frame_to_result` | Applies the configured frame to the AI result (event-scoped). |
| `auto_apply` | Automatically applies the selected AI theme after every capture (requires exactly 1 active theme in `active_themes`, event-scoped). When auto-print (`print[auto]`) is enabled, the finished AI result is printed instead of the original; on error, cancel, timeout, or fallback no auto-print is triggered. |
| `active_themes` | Multi-select of themes offered in the kiosk. Leave empty to show all enabled themes (event-scoped). |
| `provider` | Active provider: `gemini`, `openrouter`, `openai`, `openai_compatible`, `replicate`, `comfyui`, or `dry_run`. |
| `api_key` | Masked API key stored in `config/my.config.inc.php`. An explicit `PHOTOBOOTH_AI_API_KEY` environment variable overrides the config value. |
| `model` | Free-text model ID (no hardcoded defaults). Use the inline **Load models** icon button to fetch available models into a dropdown. |
| `text_model` | Optional text model ID used by the 1-click **Prompt per KI generieren** button in `admin/ai/` (reuses the cached provider model list as a dropdown). For Gemini, leaving it empty falls back to `model`; for OpenAI, OpenRouter, and OpenAI-compatible endpoints, select a chat/text model. |
| `base_url` | Optional custom endpoint URL (for `openai_compatible`, `comfyui`, or custom gateways). |
| `timeout_seconds` | Per-request timeout in seconds (default: `40`). |
| `max_jobs_per_event` | Single counter-based job limit per event (`0` = unlimited). Live counter and reset live under **Admin -> Reset**. |

### Customize the kiosk button icon
Go to **Admin Panel -> User Interface -> Icons** (expert view) and change **AI styles icon** (`icons[ai]`, default: `fa fa-masks-theater`).

### Model list caching
Clicking the **Load models** refresh icon next to `ai[model]` queries the selected provider live and stores the returned model list in the server config (`ai[cached_models]`, `ai[cached_models_provider]`, `ai[cached_models_base_url]`). Reloading the admin page restores the dropdown immediately without hitting the provider again.

---

## Supported Providers

| Provider | Image-to-Image Endpoint | Model Listing | Notes |
| :--- | :--- | :--- | :--- |
| `gemini` | Gemini multimodal API | `GET /v1beta/models` | Default reference provider. |
| `openrouter` | `POST /api/v1/images` (`input_references`) | `GET /api/v1/images/models` | Filters for image-input models. Also shows key budget (`Restbudget: $X / $Y`) via `GET /api/v1/key`. HTTP `402` maps to `BUDGET_EXCEEDED`. |
| `openai` | OpenAI image edits API | `GET /v1/models` | Bearer authentication. |
| `openai_compatible` | `<base_url>/v1/images/edits` | `GET <base_url>/v1/models` | Custom endpoint with SSRF protection. |
| `replicate` | Replicate predictions API | `GET /v1/collections/image-generation` | Returns sorted `owner/name` slugs. |
| `comfyui` | `/upload/image`, `/prompt`, `/history`, `/view` | `GET /models/checkpoints` (404 fallback: `/object_info/CheckpointLoaderSimple`) | Uses workflow templates from `config/ai-workflows/` with placeholders `{{IMAGE}}`, `{{PROMPT}}`, `{{NEGATIVE_PROMPT}}`. |
| `dry_run` | Local replay | none | Offline testing without API calls. |

---

## Google Gemini API key and costs

Gemini is the default provider for AI Themes. Image generation models need a paid billing account linked in Google AI Studio; the free tier does not cover them.

### Creating an API key

1. Open [Google AI Studio](https://aistudio.google.com/) and sign in with your Google account.
2. Go to **API keys** and create a new key. Attach it to a Google Cloud project with billing enabled.
3. Paste the key into **Admin Panel -> AI -> `api_key`**, or pass it via the `PHOTOBOOTH_AI_API_KEY` environment variable.
4. Set `provider` to `gemini`, click **Load models**, and pick an image-capable model for `model`. If you want a separate model for the 1-click prompt generator in `admin/ai/`, set `text_model`; leaving it empty falls back to `model`.

### Google AI Pro subscription credit

If you already pay for **Google AI Pro** (around €22 / $21.99 per month), the plan currently includes **$10 (roughly €10) in monthly Google Cloud credits** that count toward Gemini API calls in Google AI Studio.

Claim the credit on the primary account that holds the subscription. Family-group members do not get their own balance. Once you link a Google Cloud billing account to your AI Studio project, API usage draws from the credit balance before charging your card. Unused monthly grants carry over and stay valid for 12 months. Google changes prices and plan perks occasionally, so double-check the billing page in AI Studio before an event.

### Estimated costs per image and event

Google bills Gemini image models by tokens, but output image tokens follow fixed steps per resolution. The input photo and prompt add a fraction of a cent, so the output image makes up almost the entire cost.

| Model | Per image (standard tier) | Per 100 images | Rough count per $10 credit |
| :--- | :--- | :--- | :--- |
| `gemini-2.5-flash-image` (legacy) | ~$0.039 (1K) | ~$3.90 | ~250 images (1K) |
| `gemini-3.1-flash-image` | ~$0.067 (1K) / ~$0.101 (2K) | ~$6.70 (1K) | ~145 images (1K) |
| `gemini-3-pro-image` | ~$0.134 (1K or 2K) / ~$0.240 (4K) | ~$13.40 (1K/2K) | ~70 images (1K/2K) |

Prices are USD standard-tier rates and can change; check Google's pricing page for current numbers.

A few things add up faster than expected at a party. Collages transform each photo separately, so a 4-photo collage costs four times as much as a single shot. Test previews generated inside `admin/ai/` also hit the API. Set `max_jobs_per_event` under **Admin -> AI** to keep event spend capped.

---

## Theme Prompt Manager (`admin/ai/`)

Use **Admin Panel -> AI -> Theme Prompt Manager** (`http://localhost/admin/ai/`) to manage prompts and themes separately from global settings:

- Create and edit themes in a modal (name, unique slug, prompt up to 1,500 characters, negative prompt up to 500 characters). Theme activation is controlled solely via **Admin -> AI -> Active themes (`ai[active_themes]`)**.
- Click **Prompt per KI generieren** inside the modal to generate `prompt` and `negativePrompt` directly from your configured event and start screen texts (uses `ai[text_model]`, or `ai[model]` fallback on Gemini).
- **Protected Auto-Theme (`event-auto`):** A built-in system theme that can be included/excluded via **Admin -> AI -> Active themes (`ai[active_themes]`)** and reordered, but not edited, duplicated, or deleted. When active alongside `ai[enabled]`, saving changed event/start screen texts automatically regenerates its prompt and preview image in the background via `bin/ai-worker.php --auto-theme`. You can also inspect it read-only or trigger **Neu generieren** manually in `admin/ai/`.
- Use `{Option A|Option B|Option C}` spintax groups in prompts or negative prompts for automatic variety. Each single generation picks a random option per group, and collages rotate through options from a random starting offset so frames within the same collage differ.
- Generate preview images directly in the modal from a demo image (counts toward the event usage counter and shows provider text output or errors in the modal).
- Reorder themes via drag-and-drop, duplicate, or delete themes.
- Import and export themes as JSON (`private/ai/themes.json`).
- Uses Post/Redirect/Get (`303 See Other`) with session flash feedback so reloading the page does not repeat the last action.

---

## Creating Theme Prompts with an AI Assistant

You can generate ready-to-import theme definitions with ChatGPT, Gemini, or Claude. Keep these six rules in mind:

1. Start prompts with the strict subject lock: **`STRICT: edit photo. Keep ONLY exact original subjects (same count, identity, species, face, pose). If 0 people in photo, keep 0 people. NEVER add strangers, crowds, or background people.`**
2. Keep prompts **short and terse (Caveman style)**, around 350 to 550 characters, with compact `Style:`, `Props:`, `Scene:`, and `Light:` labels.
3. Never mention crowds, spectators, or paparazzi inside the scene description; models treat them as permission to invent strangers.
4. Add **3–4 `{Option A|Option B|Option C}` spintax groups** (props/outfits, scene, light, details) so repeated generations and collage frames look varied.
5. End with **`Quality: balanced exposure, natural skin, crisp faces, clean white balance. ZERO extra people.`** and put `extra people, strangers, background people, crowd, bystanders, photobombers, added person` first in `negativePrompt`.
6. Respect the schema limits: `name` ≤ 40 chars, `slug` lowercase `[a-z0-9-]`, `prompt` ≤ 1,500 chars, `negativePrompt` ≤ 500 chars.

### Copy-paste meta-prompt

```text
Create a Photobooth AI Theme JSON definition for: [YOUR EVENT OR THEME, e.g. 90s Neon Party, Pirate Ship, Oktoberfest].
Display name language: [LANGUAGE, e.g. German or English].

Return ONLY valid JSON matching this exact structure (ready to import in admin/ai/):
{
  "themes": [
    {
      "id": "lowercase-slug",
      "slug": "lowercase-slug",
      "name": "Short display name (max 40 chars)",
      "enabled": true,
      "prompt": "...",
      "negativePrompt": "...",
      "profileIds": [],
      "sortOrder": 100
    }
  ]
}

Rules for the theme:
- Write `prompt` and `negativePrompt` in terse English (Caveman style, target 350 to 550 chars, hard max 1500).
- Start `prompt` with: "STRICT: edit photo. Keep ONLY exact original subjects (same count, identity, species, face, pose). If 0 people in photo, keep 0 people. NEVER add strangers, crowds, or background people."
- Use compact labeled sections: "Style: ... Props: {...}. Scene: {...}. Light: {...}."
- Include 3 to 4 non-nested spintax groups using `{option A|option B|option C}` syntax with 3 to 5 concrete options each.
- Never mention crowds, spectators, audiences, paparazzi, or extra people in the scene description.
- Keep faces clearly visible (no closed helmets, no opaque sunglasses covering eyes).
- End `prompt` with: "Quality: balanced exposure, natural skin, crisp faces, clean white balance. ZERO extra people."
- Start `negativePrompt` with: `extra people, strangers, background people, crowd, bystanders, photobombers, added person, replaced subject, different person, gender swap, human replacing animal, missing persons, deformed faces, hidden faces, extra limbs, plastic skin, bad lighting, readable text, watermark, cartoon`.
- Limits: `name` <= 40 chars, `prompt` <= 1500 chars, `negativePrompt` <= 500 chars, `id` and `slug` identical lowercase `[a-z0-9-]+`.
```

---

## Kiosk & Collage Behavior

- **Theme picker:** If exactly **1** theme is active, tapping the **AI** button starts transforming immediately. If **2 or more** themes are active, the native `#aiThemeModal` modal opens with large preview cards and a privacy notice.
- **Cancel & fallback:** While processing, the native loader stage shows progress and a cancel button. On cancel, timeout, or provider error, the original photo remains untouched.
- **Single photos:** Always sends the unframed original from `data/tmp/` to the AI provider. When `apply_frame_to_result` is enabled, the frame is applied only if `picture[take_frame]` is enabled, following `picture[extend_by_frame]`.
- **Original retention (`data/tmp/`):** While AI Themes are enabled for photos or collages, Photobooth keeps the unframed originals in `data/tmp/` even if `picture[keep_original]` is disabled so guests can apply or retry themes. These files are removed on **Admin -> Reset -> Remove media**.
- **Usage counter:** Each queued AI job increments the event usage counter immediately at enqueue time (so failed jobs also count and concurrent requests cannot bypass `max_jobs_per_event`). Collages count each additional frame (`index > 0`) as it completes. Admin test previews (`api/ai/test.php`) also increment the counter without enforcing `max_jobs_per_event`.
- **Collages:** When `enable_collage` is enabled, Photobooth transforms each single collage photo (`<base>-0.jpg`, `<base>-1.jpg`, ...) with progress `(completed/total)` and reassembles them with `Collage::createCollage()` using your configured collage layout, background, text, and `collage[take_frame]` (`once` applies the outer frame, `off`/`always` skips it).

---

## Security, Privacy & Selfhosted (ComfyUI)

- **No secrets in Git or frontend:** API keys stay in `config/my.config.inc.php` (or `PHOTOBOOTH_AI_API_KEY`) and are never sent to the kiosk frontend.
- **Privacy notice:** Guests see an external AI processing notice inside `#aiThemeModal`. Photos are only sent when a guest actively selects a theme.
- **SSRF guard (`UrlGuard`):** Configurable provider URLs must use public `https://` or loopback `http://127.0.0.1` / `localhost`. Private LAN IPs (`192.168.x`, `10.x`) and Tailscale (`100.64.0.0/10`) are blocked (`SSRF_BLOCKED`).
- **Remote ComfyUI on a home PC:** Bind ComfyUI to `127.0.0.1:8188` only and expose it either via **Cloudflare Tunnel + HTTPS reverse proxy with Bearer token auth** (`ai[api_key]` is sent automatically as `Authorization: Bearer <token>`) or via a **local VPN/SSH loopback forward** to `http://127.0.0.1:8188` on the Raspberry Pi.

---

## Troubleshooting

- **`NOT_CONFIGURED`:** Check that both `ai[api_key]` (or `PHOTOBOOTH_AI_API_KEY`) and `ai[model]` are set for the selected provider.
- **`BUDGET_EXCEEDED`:** Either the local `max_jobs_per_event` limit was reached (reset under **Admin -> Reset -> Reset AI usage counters**) or OpenRouter returned HTTP `402` (top up credits or raise the key limit).
- **`SSRF_BLOCKED`:** Replace private LAN/VPN URLs with a public `https://` URL or a local loopback forward (`http://127.0.0.1:...`).
- **SSL certificate error on Windows (`unable to get local issuer certificate`):** Download Mozilla's `cacert.pem` and configure `curl.cainfo` and `openssl.cafile` in your `php.ini`, then restart PHP.
