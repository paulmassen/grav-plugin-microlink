# Changelog

## v1.5.0

- Add a `microlink` shortcode for the Grav Shortcode Core plugin.

## v1.4.3

- Apply preview-card styles globally instead of only inside `.markdown-body`, so cards are visible with themes that render content in another container.

## v1.4.2

- Support preview-marked internal links, including Grav Markdown links such as `/community-run-2026?classes=link-preview`.

## v1.4.1

- Load Grav-native language catalogs for French, English and Spanish instead of a custom combined catalog.
- Translate API error messages and inject translated browser preview states from Grav on every page.

## v1.4.0

- Add French, English and Spanish translations for every visible administration setting and browser preview state.
- Select browser preview text from the document language, with English as fallback.

## v1.3.0

- Reject malformed and non-public target URLs before they reach Microlink.
- Add strict endpoint routing, JSON security headers, bounded cURL requests and cache locks.
- Cache only validated bitmap images and correct the local image extension on first request.
- Make link previews work outside `.markdown-body`, use safe DOM construction and provide French loading/error states.

## v1.2.0

### 2026-01-28

- Added cache for images.
