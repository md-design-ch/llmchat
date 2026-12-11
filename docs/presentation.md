# Project presentation (/chat/presentation)

German technical-interview deck for WPHH Registration at
`https://mdsolutions.swiss/chat/presentation`, protected by the Study Chat login.
MDSolutions redirects `/presentation` and `/de/praesentation` here.

The deck retains the original content, order and architecture diagrams. The requested
changes are limited to removing the preparation-findings slide, replacing the old
improvement slide with the mobile-planning reflection, and using a simple thank-you
without suggested interview questions. There are 20 slides in one continuous sequence.

The reflection explains asking about future mobile plans earlier and, if an app is
foreseeable, starting with React for the web and a common PHP / Symfony API. Web and
native app still have their own UI; the shared API reduces parallel integration work.

- Arrow keys, Page Up/Down or a clicker move between slides; URL hashes open a slide.
- P opens the presenter view with notes, next slide and timer.
- F toggles fullscreen. Keys 1–5 select roles on slide 12.
- CSS, JavaScript and masked product screenshots are in `presentation_assets/` and are
  served through the authenticated controller's fixed allowlist.
- Text and notes are in `translations/presentation.de.yaml`.

Code is baked into the fpm image. Deploy by pulling the committed version, building
fpm, and recreating only that service. Validate Twig and YAML, both rendered views,
slide navigation and layout, and public login/redirect behavior.
