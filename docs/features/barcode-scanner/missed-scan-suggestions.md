# Missed scan: "Is it this one?" and Open Icecat

A scanned barcode the catalogue does not know used to end in "not found, add it as a new puzzle" - although the
puzzle is often in the catalogue already, only without its barcode. Since 2026-12 a missed scan suggests the puzzle
it most likely is, and the player confirms with one tap. Jan's calls (2026-12-07): "brand code inside the ean is
great if precise", "icecat is ok", Icecat "as a fallback when there is nothing on our side (spinner, short timeout,
never in the way when Icecat is slow or down)", no box-front photo recognition for now, nothing paid.

Where: the add-time form's scanner (`assets/controllers/time_form_autocomplete_controller.js`) and multiscan's
"not found" sheet (`MultiscanTray`, members only). Other scanner surfaces (header search, `/puzzle`, site search)
treat a scan as a text search and are unchanged.

## 1. The brand code in the barcode

Many brands build their EAN from their own GS1 prefix + their article number + the check digit: Trefl `10556` is
`5900511 10556 8`. So a code we do not know still names the puzzle: a puzzle **of that brand, without an EAN**, whose
brand code is that number. `Value\BrandCodeInEan` holds the rules - only exact ones, each measured on production
(2026-12-07) against the puzzles that hold both codes (the share whose stored EAN the rule gives back):

| Brand | Prefix | Rule | Measured |
|---|---|---|---|
| Ravensburger | 4005556 | 5 digits + check (`14482` ↔ `4005556144822`) | 97 % |
| Ravensburger (since 2021) | 4005555 | the last 5 digits of the article `120xxxxx` (`12000255` ↔ `4005555002550`) | 97 % |
| Trefl | 5900511 | 5 digits | 97 % |
| Clementoni | 8005125 | 5 digits | 95 % |
| Schmidt | 4001504 | 5 digits | 94 % |
| Educa | 8412668 | 5 digits | 97 % |
| Heye | 4001689 | 5 digits | 99 % |
| Jumbo (5-digit codes) | 8710126 | 5 digits | 93 % |
| Gibsons | 5012269 | 5 digits | 98 % |
| Enjoy | 5949194 | 5 digits | 98 % |
| Bluebird | 3663384 | 5 digits (`70315-P`, `F-91166`) | 96 % |
| Cobble Hill (UPC-A) | 625012 | 5 digits (`80107` ↔ `625012801072`) | 96 % |
| Eurographics (UPC-A) | 6281366 | 4 digits of `6000-xxxx` | 92 % |
| Castorland | 5904438 | 6 digits that end with the check (`C-104116-2` ↔ `5904438104116`) | 75 % |
| Dino | 8590878 | 6 digits | 95 % |

No rule for brands whose codes are not in their EAN (White Mountain, Jumbo's 10-digit codes). A stored code matches
in every form players type it: with or without the check digit glued after it, a leading zero left out (exactly 4
digits for a 5-digit article), the brand's letters (`ENJOY-1738`, `DI532984`, `6000-0846`). A shorter number that only
ends alike never matches.

Ravensburger re-uses old 5-digit article numbers for different puzzles, so **several suggestions for one code are
normal** - the player picks; nothing is ever linked by itself.

**Read side** (`Query\FindPuzzlesByBrandCodeInEan`): the brand by our brands' own EAN prefixes
(`GetManufacturers::allByEanPrefix()`, so duplicated brands count too), puzzles without an `e:` line in
`search_codes`, not confirmed "No barcode on the box", never hidden (`hide_until`) nor with a secret picture
(`hide_image_until`) - the same filters as the barcode lookup itself. A cheap `LIKE` on the last 4 article digits
narrows the rows, the exact rule decides in PHP; most solved first, 5 at most.

The lookup (`SearchPuzzleByEanController`, `puzzle_by_ean_search`) adds `suggestions` to its "not found" answer only
(puzzle shape + `option` for the picker + `imageUrl`, `brandName`, `brandCode`, `reason: brand_code`) - a found code
answers exactly as before.

## 1b. Another player's pick that waits for a moderator

Since 2026-12-30 (Jan: "ok do it"). A code no puzzle has, whose puzzle is then picked by name, becomes a change request
(`typed-barcode.md`) - and until a moderator decided, everybody else with the same box still read "not found": 195 scans in
the three weeks before, 72 in the last one. Now that puzzle comes first under "Is it this one?"
(`Query\FindPuzzlesByWaitingEan`; `Services\MissedScanSuggestions` = these, then the brand codes of §1, 5 at most - one place
for the lookup, multiscan and the link's own check). `reason: player`; who picked it is never sent.

- **A yes is the second opinion:** the link goes the way of every tapped suggestion (`LinkEanToPuzzle`) - a puzzle without a
  code gets it at once. The decision of 2026-12-22 stands for the first player: one pick by name always waits for a moderator.
- **Never one's own pick:** the query leaves out the scanning player's suggestions and the link endpoint computes it again, so
  nobody confirms themselves by scanning twice.
- **The first player was right too:** their suggestion of just this code is approved in their own name with the write
  (notification, karma), not closed as "has it already". One that asks for more keeps waiting.
- **A puzzle with another code** (a newer edition) is suggested as well - one tap instead of a search - but its code still
  waits for the moderator.
- Signed-in players only, like everything that waits for a moderator (Jan, 2026-12-04).
- Not suggested: a puzzle the code was declined for before, a proposal of the internal API or the image pipeline, and
  what §1 leaves out (hidden, secret picture, "No barcode on the box").

## 2. Open Icecat, the fallback

[Open Icecat](https://icecat.biz/) is the free part of a large product catalogue (brands upload their data). Asked
only when the lookup found no puzzle **and** suggested none, from the add form of a signed-in player.

- `Services\Icecat\IcecatLookup`: one GET to `https://live.icecat.biz/api?UserName=…&Language=en&GTIN=<13 digits>`,
  **2.5 s hard limit** (`timeout` + `max_duration`). Timeout, network error, 5xx, an answer it cannot read = `null`
  and one **info** line in the `barcode_scanner` channel - never an exception, never a warning (Sentry): Icecat slow
  or down is routine. 400 with Icecat `StatusCode` 16 ("The GTIN can not be found" - what it answers today), 404
  (unknown) and 403 (only in the paid Full Icecat - Ravensburger, Jumbo's newer codes) mean "not known". **Icecat
  refusing our account** (404 with `StatusCode` 3 "the Icecat user is unknown" or 18 "Not found user by API Token" -
  a wrong or rotated `ICECAT_USERNAME` / `ICECAT_API_TOKEN`) is a failure, never cached as "not known", and a
  **warning** (`IcecatFailure::$accountRefused`): only a person can fix it, otherwise every lookup stays empty.
- Cache pool `icecat_lookup_cache`: a product 30 days, "not known" 7 days, a failure never (the next scan asks again).
- What is read: `Brand`, `ProductName` cleaned into a puzzle name (`cleanName()`: without the brand, the article
  number, "Puzzle", "1,000 Pieces" and what follows; null when only a number is left - many products list just the
  code), the piece count from the feature named "…pieces…", `BrandPartCode` (not when it is the barcode itself). A
  product that is no puzzle (a board game of the same brand) is nothing.
- `Query\FindPuzzlesLikeIcecatProduct`: our brand by the code's prefix, else by the exact brand name (trim + case);
  the brand's puzzles whose brand code is Icecat's (a `c:` line) or whose name is similar (≥ 0.6, `PuzzleTextSearch::
  nameSimilarity()`) with the same piece count - code matches first. Never hidden nor secret.
- Endpoint `GET /{_locale}/puzzle-by-ean-icecat/{ean}` (`SearchPuzzleByEanIcecatController`,
  `IS_AUTHENTICATED_REMEMBERED`, private): `{found: false}` or `{found: true, product, brand, candidates}` - never an
  error status.

**Switch:** `ICECAT_USERNAME` (`.env`: `openIcecat-live`, Open Icecat's public account - no key, no cost). Empty = off:
the page never asks and never shows "Looking it up…" (`icecat_lookup_enabled()`), the link endpoint does not look.
`docs/features/feature_flags.md`. **Production** uses our own Icecat account (`ICECAT_USERNAME=myspeedpuzzling`) with its
access token `ICECAT_API_TOKEN` (Infisical, sent as the `api-token` header; Icecat answers "the Icecat user is unknown"
for that account without it). The token is optional: empty sends no header.

**Licence (Open Icecat terms):** the credit "Product data: Icecat" is shown wherever its data is shown; lookups only -
nothing from Icecat is stored in our database (only in the cache), nothing is used to train models. Icecat's images
are **not** shown: a hotlinked picture would tell Icecat the IP address of every player who scans.

The backfill use (filling barcodes of catalogue puzzles from Icecat in bulk) is a separate, admin-run job - not part
of this.

## 3. In the add-time form

Today's "not found" stays exactly as it was (brand chosen by prefix, new-puzzle fields open, the EAN filled in, the
message). Below the message, in the same box. Kept short on a phone (Jan, 2026-12-07): once there is a puzzle to
suggest, the long message turns into one line - "EAN … isn't in our puzzle database yet." (`notFoundShort`); rows carry no tag.

- **Suggestions:** "Is it this one?" - a row per puzzle: thumbnail (fixed 40 × 40, no jump when it loads), name,
  brand · pieces · brand code and "This one". A tap selects the brand and the puzzle in
  the pickers (the new-puzzle fields close as for any chosen puzzle), the other rows go and the picked one says
  "Picked. The barcode is added when you save."
- **No suggestion, Icecat on:** "Looking it up…" with a spinner - only when the answer takes longer than 250 ms (a
  cached answer shows no blip). The page gives up after 3 s (second guard; the server after 2.5 s). Found with
  catalogue puzzles: those as rows (no "Looks like" line - the row already says brand, name and pieces). Found without:
  "Looks like: Trefl · Dogs in the garden · 1000 pieces" and "Add
  it" which fills only what the player left empty - brand (ours, else Icecat's name as a typed brand), the name as a
  new puzzle, pieces, brand code. Then the credit line. Nothing found, slow or down: the spinner line goes and the
  page is today's.
- **Linking:** never on the tap. When the form is **sent** with the picked suggestion still chosen, the browser posts
  the link beside the save (`fetch` with `keepalive`, the answer is not read) - `POST /{_locale}/scan-suggestion/
  {puzzleId}/link` (`LinkSuggestedPuzzleEanController`, JSON + `X-CSRF-Token`, stateless id `scan_suggestion_link`).
  It links **only a puzzle the server itself suggests for that code** (the suggestion is computed again: brand code,
  else Icecat's cached answer) - so it cannot put an arbitrary code on an arbitrary puzzle - with multiscan's policy
  `LinkEanToPuzzle`: a puzzle without a code gets it at once (self-approved audit change request + karma), one with
  another code gets a proposal for review, a code another puzzle carries is refused (409, info log). The add form's
  own handlers are untouched: a wrong tap corrected before saving links nothing.

The form's markup only gains data values on the controller element (`_solving_time_form.html.twig`, only while no
puzzle is preset). Works the same in the iOS and Android shells (plain `fetch`, no native bridge needed).

**An existing puzzle picked by name instead** gets the code as a change request, and typing a number works like a scan:
`typed-barcode.md` (2026-12-22).

## 4. In multiscan

The "not found" sheet lists the same suggestions above its search ("Is it this one?", tag "Picked by another player" or
"Brand code matches", "This one") - a tap is multiscan's existing `link` action (`MultiscanTray::resolveSuggestions()`). Open
Icecat is not asked there yet (the sheet is a Live component; a server-side wait of up to 2.5 s would block the
re-render) - a later step if players want it.

## 5. Tests

`BrandCodeInEanTest` (the real pairs above + look-alikes), `IcecatLookupTest` (MockHttpClient: product, cache, 400-16/404/403
cached, a refused account not cached + a warning, timeout/5xx/network/unreadable not cached and only an info line, the 2.5 s options, switched off, names),
`FindPuzzlesByBrandCodeInEanTest` (forms of the code, hidden / secret / no-barcode / other brand / with an EAN never
suggested, Icecat matching), `ScanSuggestionsControllerTest` (the three endpoints, the test double
`Tests\TestDouble\IcecatHttpMock`, wired on in `config/services_test.php`).
