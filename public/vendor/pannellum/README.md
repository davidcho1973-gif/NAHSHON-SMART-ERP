# Pannellum 2.5.7

Pinned upstream compiled assets, self-hosted for the authenticated CAD panorama viewer.

- Upstream: https://github.com/mpetroff/pannellum/tree/2.5.7
- Download documentation: https://pannellum.org/download/
- JavaScript: https://cdn.jsdelivr.net/npm/pannellum@2.5.7/build/pannellum.js
- CSS: https://cdn.jsdelivr.net/npm/pannellum@2.5.7/build/pannellum.css
- License: `LICENSE` (MIT, upstream COPYING).

The ERP does not send uploaded site images to the upstream CDN or a third-party viewer.
Application code enables `escapeHTML` and uses authenticated same-origin image URLs.
