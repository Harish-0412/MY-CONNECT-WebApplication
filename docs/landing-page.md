# MY CONNECT landing page

Open `/welcome` on the MY CONNECT web origin. The product wordmark on the account screens links to this public introduction. The main action opens the existing workspace at `/`, where the current session determines whether to show sign-in, MFA, or the directory.

## Reference study

The observations below combine a browser review of the live homepage with its markup, styles and animation code. Durations describe declared timelines. Scroll-linked sequences advance with scroll position, so their timeline units do not predict how many seconds a visitor sees them.

| Component | Incredibles behavior | MY CONNECT treatment |
| --- | --- | --- |
| Navigation and hero | Pricing anchor, contact trigger, language switch, award list and client marks surround the headline. The hero content and fluid layer move together by up to half a viewport as the section exits. | Workforce and plans anchors lead to product information. The headline, short description and workspace CTA share a center line, over a fine dot field. The interactive scope diagram appears further down alongside the tour. |
| Cursor over text | An 8 px dot follows the eased pointer in eligible canvas regions. Each tick closes 12% of the remaining distance. Motion also injects velocity and dye into a WebGL fluid simulation, which composites a text mask. Offscreen canvases skip simulation. Touch uses a static render for the fluid layer. | The hero uses a CSS dot grid. A small canvas wake bends and brightens nearby dots along the mouse path, fading when the pointer stops. Touch and reduced-motion settings keep the static field. A separate radial highlight follows the mouse inside the role diagram. The native pointer remains visible. |
| Buttons and links | The primary button moves its first label up, wipes in a second surface with an expanding ellipse, then reveals the incoming label and icon after a 350 ms delay. Text links draw an underline from an edge. | The CTA fills upward, changes text color and shifts its arrow. Focus activates the same CTA treatment. |
| Feature stack | Four incoming cards rise and rotate from edge-on to face-on. Earlier cards shrink and darken as each new one settles. The heading recedes and the stack moves away on exit. | The centered feature heading stays in view as four portrait cards accumulate in front of it. Artwork occupies the upper area of each card, with the title and description aligned left below it. On supported screens one scroll timeline controls card entry and the scaling and shading of earlier cards. Short viewports and reduced-motion settings use a vertical list. |
| Art inside the cards | The four SVG assets have their own scheduled geometry animations. Diagonal squares shift, graduated bars change levels, circles travel sideways and nested diamonds expand. The card’s scroll transform and its internal animation run separately. | Hovering anywhere on a card spreads directory rings, turns team nodes, twists activation frames or fans role markers. Each layer has a staggered transition and reverses on exit. The headings and descriptions carry the meaning on touch screens. |
| Portfolio and proof | A second, independent 2D canvas stamps clipped project thumbnails after sufficient pointer travel. Each thumbnail inherits velocity, slows and collapses. An idle pattern resumes after about five seconds. A masked testimonial, poster-backed looping showreel with modal playback, and delivery list provide proof. | The walkthrough section stamps miniature directory tiles behind its heading. Its button opens a keyboard-accessible three-step product tour using illustrative data. |
| Interstitial and pricing | A scroll timeline splits the interstitial headline into lines and brings them into view with staggered translation, scaling and opacity. A sliding pill switches between a four-step estimate form and recurring plan cards. | A two-line invitation reveals as the visitor scrolls. Its rollout link jumps to Plans and pricing, where Initial setup and Ongoing operations share a sliding selection indicator and cross-fading panels. |
| FAQ | Each disclosure expands its answer wrapper over 500 ms while the text rises and fades in over 600 ms. Closing has its own height timeline. | Native disclosures support mouse, touch and keyboard. The answer has a short opening animation. |
| Final CTA, modal and footer | A full-size closing headline shares a canvas with bouncing shapes and collapsing trails. Contact actions open a shared dialog. Legal, privacy and email links close the page. | The closing CTA links directly into the workforce application. Account recovery uses the existing recovery route. |

Sources: [homepage and embedded styles](https://incredibles.dev/), [page component timelines](https://incredibles.dev/_nuxt/D5jJLml9.js), [fluid renderer](https://incredibles.dev/_nuxt/C52vxEqk.js), [showreel component](https://incredibles.dev/_nuxt/Co-GT-QY.js).

## Configure the page

The implementation lives in `web/src/app/welcome/`. It uses Next.js, React, native HTML controls and CSS. The reference delivers Nuxt bundles for its own site. MY CONNECT renders its own components and assets.

| Change | Where to edit |
| --- | --- |
| Hero copy, metadata, navigation, FAQ and destinations | `page.tsx` |
| Card order, descriptions and illustration selection | The `features` array in `feature-cards.tsx` |
| Role names, workspace titles and scope descriptions | Shared labels in `web/src/lib/workspace-labels.ts`; landing-specific scope descriptions in `workspace-preview.tsx` |
| Walkthrough steps, sample entries and tile-trail timing | `directory-tour.tsx` |
| Hero dot spacing, disturbance radius and decay | `dot-field.tsx` and `.dotField` in `welcome.module.css` |
| Surface colors, typography, card artwork and hover timing | `welcome.module.css` |
| Pinned card stack, tilt, depth, and scroll ranges | `feature-cards.module.css` |
| Employee lifecycle, invitation copy and reveal animations | `project-story.tsx` and `project-story.module.css` |
| Plan tabs, panel content and transition timing | `engagement-plans.tsx` and `engagement-plans.module.css` |

For a local frontend preview, run `pnpm --dir web dev` and open `http://localhost:3000/welcome`. Use the Compose gateway for end-to-end sign-in. The walkthrough and role preview use local display data and make no workforce API calls.

When adjusting motion, check a fine pointer entering and leaving all four cards, a touch viewport, keyboard activation and the operating system’s reduced-motion setting. Directory scope labels are explanatory. The API remains responsible for permissions.
