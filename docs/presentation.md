# Project presentation (/chat/presentation)

A German browser slide deck for a technical interview about WPHH Registration.
The main talk has 15 slides (about 25 minutes plus questions); seven appendix slides
support follow-up questions. It is static and does not connect to WPHH or read its data.

## Narrative

Start with the constraints and one product screenshot, then explain:

1. Why web, mobile API and workers share a Symfony application core.
2. Where synchronous persistence, queued delivery and live views have different guarantees.
3. Why status policies, opaque mobile tokens, authorization scopes and direct GPS writes fit their tasks.
4. What those decisions cost in consistency, coupling, failure handling and operations.
5. What earlier planning for a mobile app would change: React for the web and a shared Symfony API, reducing parallel client integrations.

Presenter notes include alternatives, limitations and questions to explore. Reasons are
present-day architectural explanations, not claims that historical ADRs exist. State personal
ownership precisely during the interview. Do not invent usage, latency, uptime or business
impact figures: the repository alone does not establish them.

The main talk ends with a simple thank-you, without suggested interview questions. Role demonstrations, detailed infrastructure, additional
screenshots and audit internals live in the appendix. The role demonstration
illustrates intended behavior using sample data; it is not a live authorization test.

## Sources and factual boundaries

Implementation was checked against the local sibling repository `WPHH-Registration-2026`.
Relevant files there:

| Discussion | Source |
| --- | --- |
| Shared status rules | `src/Service/TransportationDriverStatusPolicy.php` and its unit test |
| Opaque tokens, expiry and revocation | `src/Service/Mobile/MobileTokenStore.php` |
| Live-update timing and transaction guard | `src/EventListener/TransportationLiveUpdateListener.php`, `src/Service/TransportationLiveUpdateState.php` |
| Direct GPS writes | `src/Service/DriverLocationService.php` |
| Delivery identity before serialization | `src/Messenger/SmsNotificationGateMessageBus.php` |
| Send claims and monotone callback handling | `src/Service/Notification/DeliveryTracker.php` |
| Alert creation and row locking | `src/Service/Notification/DeliveryAlerts.php` |
| Missing failure transport | `config/packages/messenger.yaml` |
| Separate worker, Redis and PgBouncer session pooling | `docker/docker-compose.yml` |

Keep these distinctions when updating the slides:

- The monolith has shared code and schema; web and workers are separate processes.
  Internal module boundaries are not enforced merely by having service classes.
- Live updates are published at `kernel.response` or the job boundary after a successful
  flush, with a guard against an active transaction. Publishing remains in the HTTP response
  path, and pending updates are not a durable event log.
- A delivery ID and conditional send claims reduce duplicates; they do not promise exactly-once
  external delivery. An uncertain send can require human intervention.
- Queue persistence, a failure transport and a transactional outbox solve different problems.
  The outbox is proposed work, not an implemented guarantee.
- The status diagram is a typical path, not the complete set of allowed transitions.
- Operational check criteria on slide 13 are proposed evidence to collect, not a claim that
  all monitoring and recovery checks already exist.

## Access and files

`https://mdsolutions.swiss/chat/presentation` is protected by Study Chat's login and `^/chat`
access rule. The old `/chat/praesentation` redirects here. MDSolutions redirects its old
`/presentation` and `/de/praesentation` URLs here as well.

- `src/Controller/PresentationController.php`: deck, redirect and allowlisted asset routes.
- `templates/presentation/index.html.twig`: slides and presenter layout.
- `translations/presentation.de.yaml`: slide text and speaker notes.
- `presentation_assets/`: CSS, Stimulus controller, vendored Stimulus 3.2.2, title photo and
  screenshots from local WPHH with test data. Personal emails and phone numbers were masked
  before capture. New assets must be added to the controller allowlist.

Nginx sends `/chat` requests to PHP, so assets are served through the authenticated asset
route. Code is baked into the image; changing repository files alone does not update a running
production container. Normal deployment builds and recreates the fpm service.

## Presenting

- Arrow keys, Page Up/Down or a clicker move through the main talk. Forward navigation stops
  at the closing slide, without automatically entering the appendix.
- `A` or **Anhang / Vortrag** toggles between the appendix and the closing slide.
  `Escape` returns from the appendix to the closing slide.
- `Home` opens the title. `End` opens the closing slide in the main talk or the last appendix slide.
- A URL hash such as `#6` opens that physical slide, including appendix slides `#16`–`#22`.
- `P` opens presenter notes, next slide and a timer. Navigation and role selection sync
  between windows through BroadcastChannel.
- `F` toggles fullscreen. Keys `1`–`5` switch roles on appendix slide 21.
- Controls appear at bottom right on hover, keyboard focus or touch devices.

## Validation

Render using the installed Twig and Translation components; lint Twig, YAML and PHP inside
a PHP container. Check the rendered main and presenter views in a browser, including all
22 slides, image loading, slide bounds, keyboard navigation, the explicit appendix boundary,
deep links and role selection. A static preview can validate layout and navigation without
changing the running application or bypassing its authentication routes.
