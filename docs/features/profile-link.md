# Short profile link `/@code` and its preview card

Jan, 2026-12-16: as short as possible, easy to say, and beautiful wherever it is pasted.

## Decisions
- Only `/@code` (3-8 letters and digits, any case). No bare `/code`: it would clash with pages.
- **302**, never 301: codes change hands. The profile keeps its canonical address, so links count for it.
- **Freed codes are never blocked** (it would invite squatting). An old code follows its player through
  `player_code_change` until somebody takes it; the current holder always wins.
- Not a referral link: no cookie, no click counted.
- Card "Navy glow". Facts: puzzles, pieces and the **median** 500-piece time, shown only with **more than five** timed solo
  500-piece solves. Never the best time, never a rank. No solves: "Just started puzzling".
- Everything on the card sits in the middle 590 px: a square crop in a chat app cuts nothing off.

## As built
| Piece | Where |
|---|---|
| `/@{code}` | `ProfileLinkController`: people and search engines 302 in their language; preview fetchers (`LinkPreviewBot::fetchesPreviewOnly()`) get `profile_link/preview.html.twig`, meta tags only |
| Facts | `GetProfileCardFacts`: identity and privacy read each time, numbers kept a day (`profile_card_numbers_cache`; 10 minutes while 0). The profile page uses `ofProfile()` with the row it has: no statement more once the numbers are kept |
| Words, card address | `ProfileLinkPreview` - the profile page uses the same description and card |
| Card | `/profile-card/{id}-{locale}-{version}.jpg`, `GetProfileCard` (CardCache on disk 48 h, one request draws at a time; not kept when storage did not answer for the photo, kept with the initial when the photo is gone), `ProfileCardRenderer` |
| Ready-made pictures | `assets/profile-card`: the background and 112 px flags (from flag-icons with `rsvg-convert`; ImageMagick draws some flags wrong). A new `CountryCode` needs its flag |
| QR code | `profile_qr_code` (shared modal) + `profile_qr_code_image`, in the header's ⋯ menu |
| Address for sharing | `ProfileLinkUrl` / Twig `profile_link_url()`; a code from before the 3-8 rule keeps the long address |

## Rules
- `/@…` has two answers by User-Agent: **never publicly cacheable**, or a person gets the preview page from a shared cache.
- The card follows the player's **own** privacy setting, never the viewer's. An old card address answers with the current
  card, so going private works at once; that is why the card is cached privately only.
- A changed drawing bumps `ProfileCardRenderer::DRAWING`.

## Platforms
Sharing works in both apps without a release. Opening the link in the app: iOS reads the server's list
(`NativeAppLinks`), Android from the release that carries the new manifest lines.

## Measured (2026-12-16)
A dev-mode container on a busy Mac (load ~800), so an upper bound: first drawing 2.0 s, the kept card 0.14-0.29 s, the
preview page and the redirect 0.08-0.25 s, 100 requests at once for a new card all 200 in 1.8-4.4 s. Both code lookups
use existing indexes at production size (`custom_player_search_trgm`; `player_code_change` has ~100 rows).

## Later
- `/@code` on the shared result pictures and Puzzled cards.
- A "Track your puzzles too" strip for guests who come through a short link.
