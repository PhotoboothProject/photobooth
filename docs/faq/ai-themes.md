# AI Themes

Last updated: December 2026.

AI Themes lets guests apply a style to a photo or collage from the result screen and, optionally, from the gallery viewer.

## Quick setup

1. Open **Admin Panel -> AI** and choose a provider from the comparison below.
2. Changing providers clears the model fields, API key, and base URL in the form. Enter the new provider's **API key** and **Base URL** if required, then click **Save**.
3. Click **Load models**, search by name or ID, and choose an **Image model**. The list uses provider display names when available. Set a **Text model** to generate theme prompts if your provider supports it. For **Dry Run**, skip this step.
4. Enable AI for **Photos**, **Collages**, or both, and optionally enable **Show AI button in gallery**. Choose the **Active themes** guests can use, then save.
5. Open **Admin -> AI -> Theme Prompt Manager** and preview a theme before the event.

## Provider comparison

These are USD estimates for 100 photo edits. The landscape examples use roughly 1,350 × 760 (1K) and 2,750 × 1,530 (2K). Full HD (1920 × 1080) falls between them. Photobooth may use the provider's default size. Hosted estimates exclude separate input charges, retries, and fees.

| Provider | Setup | Best for | API cost per 100 photos (1K / 2K) |
| :--- | :--- | :--- | :--- |
| Gemini | Google AI Studio API key with billing enabled. | Use stable `gemini-nano-banana-3` for images and `gemini-3.1-flash-lite` for text. | **$3.36 / $5.04**. For Full HD, budget **$5.04** to generate at 2K and resize. [Google pricing](https://ai.google.dev/gemini-api/docs/pricing#gemini-nano-banana-3) |
| OpenAI | OpenAI API key. | Try `gpt-image-2.6-flare` for image editing and `gpt-4o-mini` for text. | **$2.37 / $4.81**. Flare at medium quality. The near-Full-HD size (1920 × 1088) costs about **$3.41**. [OpenAI calculator](https://developers.openai.com/api/docs/guides/image-generation#calculating-costs) |
| OpenAI-compatible | Gateway Base URL and API key if required. Use the model IDs listed by the gateway. | A gateway or service that exposes the OpenAI image-edit API. | 100 × your gateway's per-image rate for the selected model at 1K, 2K, or Full HD. |
| OpenRouter | OpenRouter API key. Choose a model with image input and output. Enter a chat model ID manually in `text_model` if needed. | Trying image models from multiple providers through one account. | 100 × the selected model's per-image rate at 1K, 2K, or Full HD. [OpenRouter models](https://openrouter.ai/models) |
| Replicate | Replicate API token. Choose an `owner/model` that accepts `image` and `prompt`. Check whether it also accepts `negative_prompt`. | Choosing a specific hosted image model. | **$0.98 / $1.95** if a time-billed L40S model takes 10 / 20 seconds per photo. For Full HD, use the model's measured runtime or its per-image rate. [Replicate pricing](https://replicate.com/pricing) |
| ComfyUI | Set the Base URL, choose an installed checkpoint, and supply an API workflow at `config/ai-workflows/default.example.json`. | Running image edits on your own hardware. | - |
| Dry Run | No key or model needed. | Checking the flow with the original photo. | - |

`gemini-nano-banana-2.1` has the same output prices as Nano Banana 3. `gemini-3.1-flash-lite-image` costs $3.36 per 100 at 1K and has lower input rates. `gemini-3-pro-image` costs $13.40 per 100 at either size. The older `gemini-3.1-flash-image` costs $6.70 / $10.10 at 1K / 2K. [Google pricing](https://ai.google.dev/gemini-api/docs/pricing)

In the ComfyUI API workflow, put `{{IMAGE}}` in the `LoadImage` input that reads the photo and `{{PROMPT}}` in the input that encodes the positive prompt. You can also use `{{NEGATIVE_PROMPT}}` and `{{MODEL}}` in their respective inputs. Photobooth checks the required placeholders before uploading the photo.

## Before the event

- Theme Prompt Manager imports replace the regular themes. Export first if you may need the existing themes later.
- Drag a theme or use its arrow buttons to move it. Photobooth saves the order as you go.
- Choose a **Style sort order** in **Admin -> AI** or directly in the AI Style Manager (`manual`, `name`, `most_used`, `last_used`, `random`). Pinned styles always stay on top in every sort mode. Moving a style manually while another mode is active saves the current visual order and switches back to `manual`.
- Usage counters for `most_used` and `last_used` are stored in `var/ai-jobs/usage.json`. **Reset AI usage counters** resets only day/event job limits and keeps style statistics; **Reset AI style statistics** clears the per-theme statistics separately.
- The **Uses** column shows the recorded per-style generation counter from `var/ai-jobs/usage.json` (independent of deleted gallery files).
- In the theme editor, enter a style name and click **Generate prompt with AI** to create or review both prompts. The editor sends the style name and both prompt fields. The system Auto-Theme uses event and start screen text.
- Collages process each photo separately. Preview generations also use the provider and count toward event usage.
- In the style editor, select an optional **Preview source image** before generating a preview. Choose a JPG, PNG, or WebP file up to 4 MB and 24 megapixels. Photobooth sends a resized copy to the configured provider and saves only the generated preview. Leave the field empty to use a demo image.
- Hosted providers receive the photos they process. ComfyUI runs on your own server. While AI Themes are enabled, Photobooth retains unframed originals so guests can retry or apply another theme.
- When **Show AI button in gallery** is enabled, guests can apply styles in both the overlay gallery and the standalone gallery (`/gallery/`). The button appears on original photos and AI results whenever the pre-processed non-AI original exists in `data/tmp/`, and always transforms that original (it is hidden when no `data/tmp/` original is available). Enable **Keep original images in tmp folder** (`picture.keep_original`) so pre-processed originals remain available for gallery styling. For gallery collages, **Enable AI styles for collages** must be enabled and the raw single frames must match the active collage layout.
- Deleting an AI result on the result screen brings back the original. Guests can then generate a fresh version with the same theme or delete the original separately.
- Set **Max jobs per event** in **Admin -> AI** to limit usage. `0` means unlimited.
- If model loading shows no options, save the provider and its key/Base URL first, then click **Load models** again. Check the provider, model ID, and billing or account limits if a preview fails.
