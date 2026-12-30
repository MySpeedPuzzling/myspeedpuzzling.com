# D - Store marketing: listings, screenshots, keywords, launch

Research done 2026-12-02 for the first App Store + Google Play launch. Official Apple / Google / fastlane pages were
fetched that day (Apple's App Review Guidelines: "last updated October 16, 2026"). Every claim carries a source tag
([S…] list at the end); **[sec]** = secondary source (ASO vendors' blogs, studies), **(unconfirmed)** = seen only in a
search snippet, or no source found. Policy for payments and review: [C-store-policy-payments.md](C-store-policy-payments.md).

What came out of it:
- Store texts: `ios/fastlane/metadata/<locale>/`, `android/fastlane/metadata/android/<locale>/`, checked by
  `python3 tools/store-metadata/check.py`.
- Visuals brief: [../store/storyboard.md](../store/storyboard.md) + [../store/captions.json](../store/captions.json).
- Launch: [../store/launch-plan.md](../store/launch-plan.md). Privacy and age rating: [../store/privacy-answers.md](../store/privacy-answers.md).

## TL;DR

- **The words that matter most go into the fields the stores index**: Apple indexes the name, subtitle, keyword field
  and category, **not the description** [S3][S38 sec]; Google indexes title, short and full description [S39 sec].
  "MySpeedPuzzling" is one token as far as anyone can show (no evidence it is split), so "speed puzzling",
  "jigsaw" and "puzzle" must appear as separate words in the name suffix, subtitle or keywords.
- **Apple's keyword field: we stay within 100 bytes.** Apple's own pages say "100 bytes" once [S1] and "100 characters"
  twice [S3][S4]; a live-data study found no field over 100 characters but 1,339 over 100 bytes [S36 sec], so the
  enforced limit is probably characters. Staying under 100 bytes is safe under either reading and costs only Japanese
  (3 bytes a character: ~35 characters instead of ~100) and a word in Czech. Once an upload proves characters work,
  the checker's unit can switch and ja can get more terms.
- **Add an en-GB App Store localisation.** Apple's storefronts for Czechia, Germany, France and Spain carry English
  (U.K.) as their second language, Japan carries English (U.S.) [S8]; vendor tests show the second language is indexed
  for search [S35 sec]. en-GB = a second English keyword set in exactly our main European markets. Also, the US
  storefront indexes French and Spanish (Mexico) [S8][S35 sec].
- **Category: Sports** on both stores (Apple's Sports explicitly includes recreational activities and score trackers
  [S9]); Apple secondary **Lifestyle** (hobbies). Never Games/Puzzle: we are not a game, and a wrong category is itself
  a guideline breach [S5][S9].
- **Screenshots**: the first three portrait frames show in Apple search results [S4]; one 6.9" set (1320 × 2868) is
  scaled down for every iPhone [S6]; Play wants ≥ 4 screenshots ≥ 1080 px for promotion and taglines ≤ 20 % of the
  image [S19]. Localise at least frames 1-3 per language [S41 sec].
- **Play metadata policy is strict about the title**: no emoji, no ALL CAPS, nothing about rank, price or promotion
  ("#1", "Best", "Popular", "Free", "New") [S18]. Apple 2.3.7 bans prices, trademarks and "unverifiable product claims"
  in metadata [S5]; 2.3.10 bans naming other platforms [S5].
- **Ratings**: both stores forbid incentives and review gating; both review APIs are native, so the web side can only
  signal the moment through a bridge component (none yet) [S10][S22][S23].
- **Competitors are small and new** (§12): Puzzle Tracker is the only one with traction (iOS US 690 ratings, Play 10K+);
  Hey Puzzlers copies our model but is English-only with leaderboards behind a paywall; ~20 other trackers launched in
  2025-26 with 0-10 ratings. **Gaps we can own**: public per-puzzle leaderboards and community times, a rating ladder,
  a multi-organiser events calendar with results, and native-language listings - in cs, de, es, fr and ja the local
  search terms return only games. Do **not** claim the largest catalogue (Hey Puzzlers claims 70,978 puzzles).
- **Generic "jigsaw puzzle" / "Puzzle" / ジグソーパズル belong to games** with 100k-800k ratings in every store; lead
  with tracker, timer, times, speed puzzling and competition terms instead (§13).

## 1. App Store Connect fields and limits

| Field | Limit and rules | Source |
|---|---|---|
| Name | 2-30 characters; changes need a new version after submission | [S2] |
| Subtitle | 30 characters | [S2] |
| Promotional text | 170 characters; changeable at any time without review; **not** used for search | [S1][S4] |
| Description | 4,000 characters, no HTML; "the first sentence … is the most important"; not a ranking factor | [S1][S4][S38 sec] |
| Keywords | "up to 100 bytes" [S1] vs "100 characters total, with terms separated by commas and no spaces" [S3][S4]; each keyword more than two characters [S1]. Enforced limit looks like characters [S36 sec]; **we keep ≤ 100 bytes** (safe either way) | [S1][S3][S4] |
| What's New | 4,000 characters; "isn't available for the first version of the app" (fastlane skips `release_notes.txt` on version 1.0 [S34]) | [S1] |
| Support URL | required, localisable | [S1] |
| Marketing URL | optional, localisable | [S1] |
| Privacy Policy URL | required for iOS | [S2] |
| Copyright | required; year + owner, Apple adds the © | [S1] |

**Keyword field rules** [S3][S4]: leave out words already in the name, subtitle or category, plurals of words you
already use ("considered duplicates"), "app", filler words, # and @; no competitor app names or trademarks; spaces are
allowed inside a phrase but not after commas. Keywords in different locales do not combine into phrases
[S35 sec].

**What Apple indexes**: name, subtitle, keywords, primary (and secondary) category, plus behaviour - downloads,
ratings, reviews [S3]. Developer name: vendors say yes (unconfirmed). Screenshot captions: Appfigures observed Apple
reading caption text since mid-2025 [S37 sec] (Apple has not confirmed) - our captions use the listing's own words.

**Locales** [S8]: 50 localisations; each storefront has a default language plus additional ones - Germany: de + en-GB;
France: fr + en-GB; Spain: es-ES + ca + en-GB; Japan: ja + en-US; Czechia: cs + en-GB (Apple and AppTweak disagree
which is the default; both count); US: en-US + nine more incl. fr-FR and es-MX. → We ship **en-US, en-GB, cs, de-DE,
es-ES, fr-FR, ja**; es-MX later (cheap: copy es-ES, change keywords).

## 2. Apple guidelines that bite metadata

Quotes from the guidelines of 16 Oct 2026 [S5]:

- **2.3.7**: "don't try to pack any of your metadata with trademarked terms, popular app names, pricing information,
  or other irrelevant phrases just to game the system … Metadata such as app names, subtitles, screenshots, and
  previews should not include prices … [subtitles] should not … reference other apps, or make unverifiable product
  claims." "Free" is not named, but it is pricing information → none of our texts use it.
- **2.3.1(a)**: "promoting content or services that it does not actually offer … or promoting a false price" is
  misleading marketing. → Only features that exist and are usable in the app without buying; no members-only features
  in the listing (D5).
- **2.3.3**: "Screenshots should show the app in use, and not merely the title art, login page, or splash screen."
- **2.3.8**: metadata must suit a 4+ audience; "For Kids/For Children" are reserved.
- **2.3.10**: "don't include names, icons, or imagery of other mobile platforms or alternative app marketplaces in
  your app or metadata."
- **2.3.12**: What's New must "clearly describe new features".
- **3.1.1(a)** (non-US): "apps and their metadata may not include buttons, external links, or other calls to action that
  direct customers to purchasing mechanisms other than in-app purchase." **3.1.3**: "Developers can send communications
  outside of the app to their user base about purchasing methods" → the newsletter and website may still talk about
  membership; the listings never do.
- **4.2**: "features, content, and UI that elevate it beyond a repackaged website"; 4.2.2: not "web clippings, content
  aggregators, or a collection of links". The listing therefore talks about doing things (time, log, compare), not
  about "browse our website".

## 3. Apple screenshots and previews

- **Sizes**: provide the largest iPhone set; "App Store Connect automatically scales them down" [S6]. 6.9" =
  1320 × 2868 (also 1290 × 2796, 1260 × 2736); 6.5" is required only if no 6.9" set exists [S6]. JPEG/PNG, no alpha
  [S6]. Up to 10 per size [S6].
- **Previews**: up to 3, 15-30 s, 886 × 1920 portrait for large iPhones; poster frame at 5 s by default [S7]; they
  autoplay muted, so the first seconds must carry it [S4]. Not planned for v1.
- **Search results**: "the first one to three images will appear in search results when no app preview is available"
  [S4] - portrait = three. So frames 1-3 must explain the app on their own.
- **Captions** [S37 sec]: one idea per screenshot, caption at the top, high contrast, plain readable fonts, a different
  caption on each. No hard rule on length; practitioners suggest about four words for frame 1 (unconfirmed). We aim
  for ≤ 28 characters.

## 4. Google Play

- **Fields**: title 30, short description 80, full description 4,000 characters, full- and half-width alike [S18][S20].
- **Indexed**: title (strongest), short and full description [S39 sec]; Google lists ratings, reviews and downloads
  among ranking factors and asks titles to "avoid common terms" and no "keyword spamming" [S28]. Density: repeat main
  keywords "a few times" [S39 sec]; the 2-3 % rule of thumb is a vendor myth (unconfirmed).
- **Metadata policy** [S18], quoted:
  - "Don't use emojis, emoticons, or repeated special characters in these metadata elements" (title, icon, developer
    name). "Avoid ALL CAPS unless it is part of your brand name."
  - "Don't use text or image in the app title, icon, or developer name that indicate store performance or ranking,
    price or promotional information, or that suggests relations to existing Google Play programs" - examples "App of
    the year", "#1", "Best of Play 20XX", "Popular", "10% off", "free for limited time only", "Editor's choice", "New".
  - "We also don't allow unattributed or anonymous user testimonials in the app's description"; no "word blocks and
    vertical/horizontal word lists"; no "repetitive keywords or deceptive claims like 'best game ever'". Repetitive or
    irrelevant keywords can lead to "app suspension" [S20].
- **Screenshots** [S19]: 2-8 per device type, PNG/JPEG ≤ 8 MB, sides 320-3,840 px, long side ≤ 2.3 × the short one;
  for promotion "at least four screenshots with minimum 1080px resolution"; "Taglines should not take up more than 20%
  of the image"; alt text per screenshot.
- **Feature graphic** [S19]: 1024 × 500, "JPEG or 24-bit PNG (no alpha)"; shown as the video cover and in large-format
  collections and ads; keep logo and text out of the cut-off zones; do not use "'Best,' '#1,' 'Top,' 'New,' 'Free,'
  'Discount,' 'Sale,' or 'Million Downloads.'"
- **Icon** [S27]: 512 × 512, 32-bit PNG, sRGB, ≤ 1024 KB, "Full square - Google Play dynamically handles masking",
  radius 30 % of the size, no shadow, avoid transparency.
- **Video** [S19]: one YouTube URL, ads off, embeddable; "only the first 30 seconds autoplays".
- **Release notes** [S29]: "up to 500 Unicode characters per language"; "Do not use release notes for promotional
  purposes or to solicit user actions".

## 5. Category

| Candidate | Apple definition [S9] | Fit | Verdict |
|---|---|---|---|
| **Sports** | "professional, amateur, collegiate, or recreational sporting activities", examples include score trackers | Speed puzzling calls itself a sport (championships, rankings, timed results); the app is a results/time tracker | **Primary, both stores** |
| Lifestyle | "general-interest subject matter", examples include hobbies | True for the hobby side; crowded with big consumer brands | **Apple secondary** |
| Social Networking | includes "special interest communities" | Fits the community, but suggests a feed app | No |
| Entertainment | TV, movies, fan clubs | Weak fit | No |
| Games / Puzzle | "interactive activities for entertainment" | Not a game; a wrong category breaches the guidelines [S5]; on Play it makes the app a Game (and lists it on Google Play Games on PC) [S21] | Never |
| Play "Events" | event apps | Only one part of the product | No |

Reasoning on competition (own judgement, no measured data): Lifestyle and Entertainment top charts are full of big
consumer brands; Sports charts outside the US are dominated by league/team apps that peak on match days. A niche app
with a concentrated launch has a real chance to show in a country's Sports chart (browse traffic), and Apple indexes
the category for search [S3]. **Play tags** (up to 5, from Play Console's suggestions, "obviously relevant") [S21]: the
list could not be fetched - pick puzzle/jigsaw, hobby, competition, tracker-like tags in the console.

## 6. Ratings and reviews

- **Apple**: the system prompt shows "a maximum of three times within a 365-day period", "has no effect" in TestFlight,
  and must not be called "in response to a button tap" [S10]. Ask "after people have demonstrated engagement", not on
  first launch, with "at least a week or two between requests" [S11]. 5.6.1: custom review prompts are not allowed;
  3.2.2(x): never force a review to unlock anything; "paid, incentivized, filtered, or fake feedback" can get a
  developer removed - "filtered" = review gating [S5]. The summary rating can be reset per version "sparingly";
  written reviews stay [S12]. Replies notify the reviewer [S12].
- **Google**: In-App Review API has an undisclosed "time-bound quota" (calls "less than a month" apart may show
  nothing); no question before it ("Do you like the app?"), no button trigger, no overlay [S22]. "Don't offer rewards
  or incentives for ratings or reviews" [S23].
- **For us**: both are native APIs (StoreKit `RequestReviewAction`, Play `ReviewManager`) → a bridge component the web
  signals after a success moment (a time saved, never during a running stopwatch). Plan in the launch plan.

## 7. Custom product pages, events, experiments (later)

- **Apple custom product pages**: up to 70; own screenshots, previews, promotional text, own keywords so the page
  appears in search for them, deep links (iOS 18+); reviewed separately [S13]. **Product page optimisation**: up to 3
  treatments of icon/screenshots/previews, app must be live [S14].
- **Apple in-app events**: up to 31 days long, promoted up to 14 days ahead, 10 published / 15 approved at once; name 30,
  short 50, long 120 characters; "Competition" and "Challenge" badges exist; no "the best"/"#1" [S15]. **A natural fit
  for real championships** once the app is live.
- **Play custom store listings**: up to 50, by country, Ads, pre-registration or a `&listing=` URL parameter [S25].
  **Store listing experiments**: up to 2 variants; one default-graphics experiment or up to five localised ones (text
  too); max 6 months; published app needed [S26].
- **When**: all need steady traffic - a few months after launch.

## 8. First review: what gets wrapper apps rejected

- Apple: over 40 % of unresolved issues are 2.1 App Completeness; the common-problem list includes "Web clippings,
  content aggregators, or collections of links" and "Not enough lasting value"; **50 % of submissions are reviewed in
  under 24 hours, 90 % in under 48** [S16].

| Risk | Rule | Our answer |
|---|---|---|
| 2.1 completeness | demo account if there is a login; back end on [S5] | Demo account in Sign-In Information (never in git); guests can browse |
| 4.2 repackaged website | [S5] | Native tab bar, native welcome, camera/photo permission strings so file inputs work [S42 sec]; listing describes actions |
| 5.1.1(v) account deletion | in-app; deactivation "insufficient"; link straight to the deletion page [S5][S17] | Profile → Edit profile → Delete my account (e-mail confirmed) |
| 4.8 login services | equivalent private option needed next to Google/Facebook/Microsoft [S5] | Planned: social sign-in hidden in the apps until the D8 hand-off exists (STATUS phase 2, not done yet); Sign in with Apple exists for later |
| 1.2 user content | filtering, report, block, contact info [S5] | Block everywhere, report on chat and comments - **gaps** in privacy-answers.md P3 |
| 3.1.1 purchases | no calls to action to buy elsewhere outside the US [S5] | D5 guard; listing silent on membership; review note neutral |
| 2.3 metadata | real screenshots, no login screen [S5] | storyboard.md |

- **Review notes** should hold: demo login (in the dedicated fields), what is native, where account deletion is, how
  report/block work, that the app sells nothing and shows no purchase links, contact [S5] - written in
  `ios/fastlane/metadata/review_information/notes.txt`.
- **Google Play, new personal accounts**: closed test with at least 12 testers opted in for 14 consecutive days, then
  "Apply for production" with questions about the test, the app and readiness; that review "usually takes seven days
  or less" [S24]. Account deletion: in-app path + a web link in Data safety that names the app or developer [S31].

## 9. Localisation impact [sec]

- Demand Gen Report via AppTweak: +128 % downloads and +26 % revenue per country after adding the local language;
  LeedDev via AppTweak: +38 % downloads from localised listings [S40] - second-hand figures.
- SplitMetrics: +36 % conversion from screenshots adapted for Japan (a puzzle game) [S41].
- AppDrift: Japanese descriptions run ~0.51 × the English length; a Japanese keyword field holds ~22 terms vs ~12 in
  English [S36].
- → All six languages are written natively (not translated), and the screenshots are re-captured per locale.

## 10. Ranking factors and launch velocity

- **Apple**: text relevance (name, subtitle, keywords, category) + downloads, ratings, reviews [S3][S4]; vendors add
  download velocity and a visibility drop under 3.5 stars [S38 sec].
- **Google**: ratings, reviews, downloads, user-experience behaviour [S28]; vendors add retention and velocity
  [S39 sec]. **Android vitals** over 28 days can lower visibility and add a listing warning above: user-perceived
  crash rate 1.09 % (8 % per device model), ANR rate 0.47 % (8 % per model) [S30]; memory thresholds may count from
  Feb 2027 [S30] - watch it, a webview app is memory-heavy.
- **First weeks**: concentrate the outreach (website users, newsletter, social) into a few days; keep crashes low;
  answer reviews; ask for reviews at success moments once the bridge exists; an in-app event around a real competition.

## 11. fastlane layout (how CI will upload)

- **deliver (iOS)** [S32][S34]: `ios/fastlane/metadata/<locale>/{name,subtitle,promotional_text,description,keywords,
  release_notes,support_url,marketing_url,privacy_url}.txt`; root: `copyright.txt`, `primary_category.txt`,
  `secondary_category.txt` (values `SPORTS`, `LIFESTYLE`, …); `review_information/{first_name,last_name,phone_number,
  email_address,demo_user,demo_password,notes}.txt` - we commit only `notes.txt`; the contact and demo fields come
  from CI secrets or are typed into App Store Connect. Locale folders: `en-US`, `en-GB`, `cs`, `de-DE`, `es-ES`,
  `fr-FR`, `ja`. deliver strips whitespace; it skips `release_notes` on the first version.
- **supply (Android)** [S33][S34]: `android/fastlane/metadata/android/<locale>/{title,short_description,
  full_description}.txt`, `changelogs/<versionCode>.txt` falling back to `changelogs/default.txt`, `images/{icon,
  featureGraphic}.png`, `images/phoneScreenshots/` (uploaded in file-name order). Locales `en-US`, `cs-CZ`, `de-DE`,
  `es-ES`, `fr-FR`, `ja-JP`. **supply does not strip**: the files are saved without a trailing newline (the checker
  enforces it).

## 12. Competitors (store scan 2026-12-02)

Ratings are per storefront (Apple lookup feed, `country=us` unless noted) or the Play page; store order is what the
search APIs returned, not a confirmed ranking. Full source URLs in [K…] below.

| App (subtitle) | Stores, category | Ratings | Model | Positioning / what it targets |
|---|---|---|---|---|
| **Puzzle Tracker** ("Track your jigsaw puzzles"), proactiveBit | iOS + Play, Entertainment | iOS US 4.7 (690), DE 26, FR 36, GB 50; Play 4.5 (787), 10K+ | Free + premium IAP and tips | The established personal organiser: collection, timer, barcode, duplicates, friends, widget. English only on iOS. Owns "puzzle tracker" [K1][K2] |
| **Hey Puzzlers: Puzzle Tracker** ("Scan the box, track your runs") | iOS (iPhone) + Play, Lifestyle | iOS US 4.8 (9); Play 500+ | Free tier 20 puzzles / 3 sessions; "Elite" $3.99/month | **Closest copy of our model**: 70,978-puzzle catalogue, solo/pairs/teams leaderboards (Elite only), 112 achievements. English only [K1][K3] |
| **IPDb** (Internet Puzzle Database) | iOS + Play (web wrapper), Entertainment | iOS 3.5 (2); Play 4.2 (12), 500+ | Free, donations | Reference database, 40,000+ puzzles; "does not offer puzzle-solving functionality" [K1][K4] |
| Puzzlr: Puzzle Tracker ("Timer, stats, memory") | iOS, Entertainment | none yet | Pro subscription | Polished personal log, 7 languages [K1] |
| Puzzle Buddy, Trinket, Cornerpiece, Jigsawd, PieceLog | iOS, Lifestyle/Entertainment | 0-3 each | Free / IAP | Personal collection + timer logs, some social (Cornerpiece, Jigsawd) [K1] |
| Speed Puzzle Timer / Puzzle Timer Stats, Speed Puzzle - Jigsaw Training, PuzzVerse, PuzzleTime, Speed Puzzling Diary | iOS (+ some Play) | 0-1 each; Play 1+-10+ | Free / IAP | Speed-puzzler timers and training journals; "speed puzzling" hints in the US store are only these app names [K1][K5] |
| Puzzled ("The puzzle platform") | iOS, Entertainment | 1 (DE) | Free | Events, results, registrations - Netherlands only. **The only events competitor** [K1] |
| Piecekeeper: Puzzle Race Timer | iOS, Productivity | none | IAP | Tool for organisers (check-in, countdown, standings) [K1] |
| PuzzleSwap; Puzzlekreis (DE) | iOS, Lifestyle | none | Free | Swap platforms [K1] |
| Jigsaw Puzzle Tracker (Mana Closet); Jigsaw Puzzle Timer | Play | 50+ / 100+ downloads | IAP / free | Play-only trackers, small [K5] |

**Games own the generic words**: App Store US "jigsaw puzzle" results are games with 400k-835k ratings; Easybrain's
Jigsaw Puzzles has DE 107,831 / FR 136,591 / ES 51,788 / JP 206,349 / CZ 7,365 ratings; on Play Easybrain has 2.42M
reviews and 100M+ downloads [K1][K5]. Every native-language generic search (skládání puzzle, puzzle sammlung,
colección de puzzles, collection puzzle, ジグソーパズル 記録/管理, スピードパズル) returned games [K6].

**What nobody else offers** (checked against full descriptions):
1. Public per-puzzle leaderboards and per-piece-count rankings, usable without paying (Hey Puzzlers paywalls them).
2. Community solve times per puzzle as the basis for "how long will this take" (others: personal logs or opinions).
3. A rating ladder (MSP Rating).
4. A multi-organiser events calendar with official results linked to player profiles (Puzzled: NL only).
5. Marketplace + borrowing next to the catalogue and times (others: swap-only or loan logs).
6. Native listings in Czech and Japanese (no real competitor), and German/Spanish/French where most rivals are
   English-only.
7. An existing web community: every rival but Puzzle Tracker launched in 2025-26 with < 10 ratings.

Not unique, so never claimed: pairs/teams (Hey Puzzlers, Speed Puzzle Training), competitions (Puzzled, Piecekeeper),
catalogue size (Hey Puzzlers claims more). Our listing does not say "free" either (§2, D5) - the advantage shows in the
screenshots: leaderboards and times visible without anything locked.

## 13. Keywords per locale and the chosen fields

Evidence codes: **[AH]** Apple search hint (autocomplete) for that storefront, **[GS]** Google web autocomplete in that
language, **[SR]** what the store search returned, **[web]** usage in articles/events [K6][K7]. No search-volume tool
was used: relevance is judgement backed by the named evidence.

| Locale | Strongest terms (evidence) | Avoid / notes |
|---|---|---|
| en | puzzle tracker [AH top hint], jigsaw puzzle tracker [AH], puzzle timer [AH], speed puzzling (relevant, low volume, only app names in hints = easy to own), jigsaw tracker, puzzle log, puzzle database [SR: IPDb first], leaderboard, competition | "jigsaw puzzle" alone (games), "puzzle collection" (games) |
| cs | puzzle na čas [GS; Puzzlemánie "soutěž ve skládání puzzle na čas" web], skládání puzzle [GS], puzzle (the community word), stopky, soutěž / mistrovství [GS "puzzle soutěž"], žebříček, sbírka, bazar / výměna [GS "puzzle bazar"], 1000 dílků [GS] | "skládačka" is generic and kids-flavoured; "speed puzzling"/"puzzle tracker" go into en-GB, which Czechia indexes |
| de | Puzzle-Zeiten / Puzzle Zeiten vergleichen [GS], Speedpuzzeln / Speedpuzzle [GS; prisma.de, news.at], Puzzle Tracker [AH top hint in DE], Puzzle Meisterschaft [GS "… ergebnisse", "… zeiten"], Stoppuhr, Sammlung, tauschen [GS], Rangliste/Bestenliste, 1000 Teile | "Puzzle Datenbank" returns chess apps |
| es | puzle/puzles (store spelling [AH]) and puzzle/puzzles (web + AEPUZZ "Campeonato de España de Puzzles") - use both, cronómetro, campeonato de puzzles [GS], intercambio de puzzles [GS], 1000 piezas, parejas / equipos (AEPUZZ categories), ranking | "rompecabezas" is more Latin American and kids-oriented in Spain |
| fr | puzzle, chrono / chronomètre, speed puzzle / speed puzzling [GS; Nice "tournoi de speed puzzling"], championnat de puzzle [GS; Open de France 2026], classement, échange de puzzles [GS], puzzle tracker [AH], 1000 pièces, duo / équipe | "carnet puzzle" returns games |
| ja | ジグソーパズル (must be present, cannot win alone), **スピードパズル** (Yanoman's established term: スピードパズル競技/大会 [web]), 大会 [GS "ジグソーパズル 大会 日本 2026"], タイム / 完成タイム, 1000ピース 時間 [GS], 記録, ランキング, 選手権 (WJPC = 世界ジグソーパズル選手権), ペア / チーム | パズル alone (block games); 難易度 is asked [GS] but difficulty is members-only, so it stays out of the listing |

**Superseded 2026-12-14**: the name is "MySpeedPuzzling Puzzle Tracker" in every language but Japanese (measured on the
release day: "Puzzle Tracker" in the name is what the first ten results share, most of them with no ratings at all) - the
fields in force are the files in `ios/fastlane/metadata` and `android/fastlane/metadata/android`. The table below is the
first proposal, kept for its evidence.

**Chosen fields** (lengths checked by `tools/store-metadata/check.py`; Apple keywords ≤ 100 bytes, no word repeated
from name/subtitle, no brand or competitor names):

| Locale | App Store name / Play title | App Store subtitle | App Store keywords | Play short description |
|---|---|---|---|---|
| en-US | MySpeedPuzzling Jigsaw Tracker | Speed Puzzling Times & Ranking | puzzle, timer, stopwatch, log, collection, leaderboard, competition, catalog, database, barcode, pairs, team | Jigsaw puzzle tracker & timer: real solve times, rankings, events, collection |
| en-GB (iOS only) | same | same | puzzle, timer, stopwatch, log, collection, leaderboard, championship, catalogue, results, pieces, pairs, team | - |
| cs | MySpeedPuzzling: Puzzle na čas | Skládání puzzle, časy, soutěže | skládačka, stopky, časomíra, sbírka, žebříček, mistrovství, bazar, dvojice, dílků, 1000, týmy | Skládání puzzle na čas: stopky, žebříčky, soutěže, sbírka puzzle a bazar |
| de | MySpeedPuzzling: Puzzle-Zeiten | Speedpuzzeln & Bestenlisten | puzzeln, speedpuzzle, stoppuhr, zeitmessung, sammlung, rangliste, meisterschaft, turnier, wettbewerb, teile | Speedpuzzeln: Puzzlezeiten stoppen & vergleichen, Ranglisten, Turniere, Sammlung |
| es | MySpeedPuzzling: Puzzles | Cronómetro, ranking, colección | puzle, rompecabezas, tiempos, campeonato, contrarreloj, piezas, 1000, 500, código, barras, parejas, equipos | Cronometra tus puzzles: tiempos reales, rankings, campeonatos y tu colección |
| fr | MySpeedPuzzling: Puzzle chrono | Temps, classement, collection | chronomètre, speed, vitesse, championnat, compétition, record, pièces, 1000, 500, catalogue, duo, équipe | Chronométrez vos puzzles : temps réels, classements, championnats et collection |
| ja | MySpeedPuzzling ジグソーパズル記録 | スピードパズル大会・タイム・コレクション | パズル, タイマー, ランキング, 管理, ピース, 時間, ペア, チーム, 選手権 | ジグソーパズルのタイム記録・ランキング・大会結果・コレクション管理。スピードパズルに。 |

**Not used on purpose**: swap words (swap, výměna, tauschen, intercambio, échange) - listing your own puzzle for a swap
is members-only, so like 難易度 (difficulty) they would draw people to a feature they cannot use in the app; browsing the
marketplace (bazar, second-hand) is free and stays. Uncertain: whether Apple matches ja keyword パズル separately from
the name's ジグソーパズル記録 (CJK tokenisation is undocumented) - kept, cheap. The es-ES name leaves 6 characters
unused: no natural Spanish word fits ("Puzzles" already carries the search term).

**Update 2026-12-03 (PR #538):** Jan asked for the puzzle library in the listings, so the keywords now carry library
terms in every locale, swap words included (swap, výměna, tauschen, intercambio, échange, 交換) next to collection and
wishlist terms. The description's Membership paragraph says that offering puzzles for a swap needs a membership. Whether
the swap words stay was open decision 2 there; Jan kept them (2026-12-03). The current keywords are the `keywords.txt` files, not the table above.

**Update 2026-12-14 (Jan):** en is "MySpeedPuzzling Puzzle Tracker" with the App Store subtitle "Jigsaw Collection & Timer";
"speed" and "puzzling" moved into the keywords. The "largest" claim also stands on App Store slide 8, next to its number.

**Update 2026-12-30 (Jan's yes, for 1.5.0):** name and subtitle stay, "Puzzle Tracker" is in the name. Our place in Apple's
public search (`itunes.apple.com/search`, 200 results; close to the App Store's order, not the same) that day: "puzzle
tracker" us 11, ca 10, au 5, gb 4, fr 4, de 3, es 2, cz 1; "speed puzzling" us, gb, ca, au 1; "jigsaw tracker" us 6, au 7,
gb 8, ca 9. Changed:

| Locale | Out | In | Why |
|---|---|---|---|
| en-US | competition | organizer, diary | "puzzle competition" 128th; first for "puzzle organizer" is an app for the same people; "diary" by judgement (139th without the word) |
| en-GB | championship | organiser, diary | the same words in both |
| de | puzzlezeiten | zeiten, tagebuch | "zeiten" joins with the name's "Puzzle" |
| fr | record | journal | "journal puzzle" 13th without the word |

Turned down: "inventory", "catalog", "barcode" (the results are games or code readers).

Why the same name on both stores: one brand string in search results, reviews and links; "Jigsaw Tracker" covers the
two strongest English phrases ("jigsaw puzzle tracker", "puzzle tracker" - Apple combines name + keyword "puzzle").
The Play full description equals the App Store description and opens with the locale's core phrase (Google indexes
it; Apple does not, so it is written for people first). Revisit after 30 days with the consoles' search-term data.

## 14. Round 2 (2026-12-02): tone, subtitles, the "largest" claim

Jan's tone decision (binding, storyboard.md "Tone"): **track first, self-improvement as the angle** (progress, personal
best, compare with others), rankings never lead. What changed in the fields of §13 and why:

| Field | Before | Now (EN; all locales in the metadata folders) | Why |
|---|---|---|---|
| App Store subtitle | Speed Puzzling Times & Ranking | **Track Speed Puzzling Times** | "Track" is the must-have word; keeps the indexed phrase "speed puzzling"; "ranking" moved to the keyword field (Apple indexes both, [S3]) |
| Keywords (en-US) | …catalog, barcode… | …ranking, progress… | the words the subtitle dropped plus the self-improvement angle; same byte budget |
| Promotional text | time, log, compare | track, get faster, compare + "590,000+ solve times: the largest public database of jigsaw puzzle times" | not indexed [S1]; Apple suggests accolades go in promo text or the end of the description [R1] |
| Description opening | tracker and timer for speed puzzling | track, see how much faster you get, beat your personal best, compare; then the verifiable claim with its numbers | the first sentence matters most [S4]; Google indexes it [S39] |
| Description | - | **Membership** section naming the members-only features | Apple 2.3.2: say which featured items need a purchase; the apps sell the membership (V1-PLAN WP10) |
| Play short description | …solve times, rankings, events… | Speed puzzling tracker & timer: log jigsaw times, see progress, compare, events | track/progress first |
| Play short description (round 3, Jan 2026-12-02, en-US only so far) | Speed puzzling tracker & timer: log jigsaw times, see progress, compare, events | **Jigsaw puzzle timer & speed puzzling community: track progress, compare, events** | "jigsaw puzzle" is the standard term ("jigsaw" alone is British / the power saw in US English) and the title has no separate "puzzle"; community next to track; keeps "timer", which appears nowhere else in the Play listing; no accolades. Other locales and the App Store subtitle: open |

**"Ultimate puzzling hub" / "Your puzzling home"** (Jan's ideas): neither store bans "ultimate" by name, but Apple's
product page guidance says to avoid generic subtitle phrases such as "world's best app" [R1] and Play's metadata policy
bans "deceptive claims like 'best game ever'" [S18] - "ultimate" is the same kind of unverifiable hype and adds no
search value. "Your puzzling home" is allowed everywhere but says nothing a searcher types. Neither is used in the
indexed fields; "Your puzzling home" could work as a promo-text or social line if Jan likes it.

**What we are verifiably the biggest at** (competitor check 2026-12-02): our homepage counts 593,171 recorded solve
times, 12,753 puzzlers, 46,652 puzzles. No competitor publishes a count of solve times or users: Hey Puzzlers lists a
70,978-puzzle catalogue but has 9 App Store ratings [R2]; Puzzle Tracker 690 iOS ratings, no counts [R3]; IPDb "nearly
30000 records", no times [R4]; speedpuzzling.com and USAJPA publish no member counts. So:
- **Safe:** "the largest public database of jigsaw puzzle solve times" - always next to its number.
- **Risky (not used):** "world's biggest speed puzzling community" - Facebook groups and national associations publish
  no sizes, so it cannot be shown.
- **False (never):** the largest catalogue (Hey Puzzlers lists more puzzles).

Where a superlative may go: Google Play bans ranking/promotion claims in the title, icon and developer name, and
"Best/#1/Top/New" in the short description; screenshots and the feature graphic must not suggest "performance,
ranking, accolades or awards" [S18][S19]. Apple bans "unverifiable product claims" in the subtitle (2.3.7) and in
creative assets (2.3.14) [S5]. So the claim lives in the long descriptions and Apple's promotional text only (the
checker enforces it); captions show only the number ("590,000+ solve times"). Under EU consumer law a factual
superlative must be provable on request (UCPD art. 12) - `refresh_numbers.py` keeps the numbers true, and the claim
should be dropped if a competitor ever publishes a bigger count. Note: the descriptions say "world's largest"; the
research recommended the narrower "largest public" - Jan's call.

**Frame count:** 8 on both stores. Nearly half of the visitors see only the first two screenshots and 7 % reach the
fifth (SplitMetrics 2024, ~3,500 tests [R5]); Play allows 8 [S19]; Apple 10 [S6]. Eight distinct frames, the story in
the first three (track → progress → compare).

- [R1] Apple, Creating your product page and Asset best practices (fetched 2026-12-02): https://developer.apple.com/app-store/product-page/ · https://developer.apple.com/app-store/asset-best-practices/
- [R2] Hey Puzzlers on the App Store: https://apps.apple.com/us/app/hey-puzzlers/id6742631904
- [R3] Puzzle Tracker on the App Store: https://apps.apple.com/us/app/puzzle-tracker/id1561473799
- [R4] About IPDb: https://ipdb.tawk.help/article/about-ipdb
- [R5] SplitMetrics benchmarks via PocketGamer.biz (2024-08-22): http://www.pocketgamer.biz/research-finds-that-app-icon-optimization-can-boost-user-numbers-by-up-to-25/

## Sources

**Apple** (fetched 2026-12-02)
- [S1] App Store Connect Help - Platform version information: https://developer.apple.com/help/app-store-connect/reference/app-information/platform-version-information
- [S2] App Store Connect Help - App information: https://developer.apple.com/help/app-store-connect/reference/app-information/app-information
- [S3] App Store search: https://developer.apple.com/app-store/search/
- [S4] Creating your product page: https://developer.apple.com/app-store/product-page/
- [S5] App Review Guidelines (last updated October 16, 2026): https://developer.apple.com/app-store/review/guidelines/
- [S6] Screenshot specifications: https://developer.apple.com/help/app-store-connect/reference/app-information/screenshot-specifications
- [S7] App preview specifications: https://developer.apple.com/help/app-store-connect/reference/app-information/app-preview-specifications
- [S8] App Store localizations: https://developer.apple.com/help/app-store-connect/reference/app-information/app-store-localizations
- [S9] Choosing a category: https://developer.apple.com/app-store/categories/
- [S10] RequestReviewAction: https://developer.apple.com/documentation/storekit/requestreviewaction
- [S11] HIG - Ratings and reviews: https://developer.apple.com/design/human-interface-guidelines/ratings-and-reviews
- [S12] Ratings, reviews, and responses: https://developer.apple.com/app-store/ratings-and-reviews/
- [S13] Custom product pages: https://developer.apple.com/app-store/custom-product-pages/
- [S14] Product page optimization: https://developer.apple.com/help/app-store-connect/create-product-page-optimization-tests/overview-of-product-page-optimization
- [S15] In-App Events: https://developer.apple.com/app-store/in-app-events/
- [S16] App Review: https://developer.apple.com/distribute/app-review/
- [S17] Offering account deletion in your app: https://developer.apple.com/support/offering-account-deletion-in-your-app/

**Google** (fetched 2026-12-02)
- [S18] Play Metadata policy: https://support.google.com/googleplay/android-developer/answer/9898842
- [S19] Add preview assets: https://support.google.com/googleplay/android-developer/answer/9866151
- [S20] Create and set up your app: https://support.google.com/googleplay/android-developer/answer/9859152
- [S21] Categories and tags: https://support.google.com/googleplay/android-developer/answer/9859673
- [S22] In-App Review API: https://developer.android.com/guide/playcore/in-app-review
- [S23] User Ratings, Reviews, and Installs policy: https://support.google.com/googleplay/android-developer/answer/9898684
- [S24] App testing requirements for new personal accounts: https://support.google.com/googleplay/android-developer/answer/14151465
- [S25] Custom store listings: https://support.google.com/googleplay/android-developer/answer/9867158
- [S26] Store listing experiments: https://support.google.com/googleplay/android-developer/answer/6227309
- [S27] Google Play icon design specifications: https://developer.android.com/google-play/resources/icon-design-specifications
- [S28] Get discovered on Google Play search: https://support.google.com/googleplay/android-developer/answer/4448378
- [S29] Prepare and roll out a release: https://support.google.com/googleplay/android-developer/answer/9859348
- [S30] Android vitals: https://developer.android.com/google/play/vitals
- [S31] Account deletion requirements: https://support.google.com/googleplay/android-developer/answer/13327111

**fastlane**
- [S32] deliver: https://docs.fastlane.tools/actions/deliver/
- [S33] supply: https://docs.fastlane.tools/actions/supply/
- [S34] fastlane source (master): `deliver/lib/deliver/upload_metadata.rb`, `supply/lib/supply/uploader.rb`, `supply/lib/supply/listing.rb`, `supply/lib/supply/languages.rb` - https://github.com/fastlane/fastlane

**Secondary** [sec]
- [S35] AppTweak, cross-localization on the App Store (2023-03-23): https://www.apptweak.com/en/aso-blog/how-to-benefit-from-cross-localization-on-the-app-store
- [S36] AppDrift, ASO localization (2026-10-27): https://appdrift.co/blog/aso-localization
- [S37] Appfigures, App Store algorithm update (modified 2026-11-17): https://appfigures.com/resources/guides/app-store-algorithm-update-2025
- [S38] AppTweak, App Store ranking factors (2026-01-28): https://www.apptweak.com/en/aso-blog/app-store-ranking-factors
- [S39] AppTweak, Google Play ranking factors (2025-06-23): https://www.apptweak.com/en/aso-blog/google-play-ranking-factors
- [S40] AppTweak, guide to app store localization (2025-05-22): https://www.apptweak.com/en/aso-blog/guide-to-app-store-localization
- [S41] SplitMetrics, ZiMAD screenshots localization case: https://splitmetrics.com/cases/zimad-app-store-screenshots-localization/
- [S42] Masilotti, App Store submission tips for Hotwire Native (2023-08-14): https://masilotti.com/turbo-native-app-store-tips

**Competitor and keyword evidence** (fetched 2026-12-02)
- [K1] Apple lookup feed (ratings, languages, categories): https://itunes.apple.com/lookup?id=1561473799,6742631904,6767252083,1642548378,6815772526,6829349206,6737433560,6766077751,6758906889,6787608046,6819863236,6798911566,6760909361&country=us and the DE feed https://itunes.apple.com/lookup?id=6756723172,6780172732,6818638997,6766303971,6745961282&country=de; product pages e.g. https://apps.apple.com/us/app/puzzle-tracker/id1561473799, https://apps.apple.com/us/app/hey-puzzlers/id6742631904
- [K2] Puzzle Tracker on Play: https://play.google.com/store/apps/details?id=com.puzzletimer
- [K3] Hey Puzzlers on Play: https://play.google.com/store/apps/details?id=com.heypuzzlers.app
- [K4] IPDb on Play: https://play.google.com/store/apps/details?id=plus.ipdb.twa ; about: https://ipdb.tawk.help/article/about-ipdb
- [K5] Play listings: Jigsaw Puzzle Tracker `com.jigsawpuzzletracker.app`, Jigsaw Puzzle Timer `com.theoldmanandthemgb.puzzletimer`, Speed Puzzling Diary `com.speedpuzzlediary.speed_puzzle_diary`, Puzzle Timer Stats `app.puzzlestats.puzzlestats`, Easybrain `com.easybrain.jigsaw.puzzles`, Jigsaw Puzzles Epic `com.kristanix.android.jigsawpuzzleepic` (all `https://play.google.com/store/apps/details?id=…`)
- [K6] Apple search hints `https://search.itunes.apple.com/WebObjects/MZSearchHints.woa/wa/hints?clientApplication=Software&term=…` (US, CZ, DE, ES, FR, JP storefronts); Google autocomplete `https://suggestqueries.google.com/complete/search?client=firefox&hl=…&q=…`
- [K7] Community wording: Yanoman スピードパズル https://www.inside-games.jp/release/prtimes/20260722/297611.html · prisma.de https://www.prisma.de/magazin/themen/Stueck-fuer-Stueck-ins-Puzzleglueck,50697109 · news.at https://www.news.at/menschen/verena-klauser-speed-puzzeln-staatsmeisterin · Xataka https://www.xataka.com/literatura-comics-y-juegos/hacer-puzzles-tambien-puede-ser-competitivo-existe-campeonato-espana-puzzles-te-puedes-apuntar · Open de France 2026 https://www.helloasso.com/associations/aubigne-detente-sport-et-loisirs/evenements/open-de-france-de-puzzle-2026-a-aubigne-racan-72 · Nice https://niceevents.nicecotedazur.org/visitables/bibliotheques-178/sessions/tournoi-de-speed-puzzling-26232?lang=en · Puzzlemánie https://tn.nova.cz/zpravodajstvi/clanek/294832-puzzle-po-roce-ovladnou-letnany · novinky.cz https://www.novinky.cz/clanek/dite-rodina-ve-skladani-puzzle-jsme-svetovou-velmoci-trenujeme-i-ctyri-hodiny-denne-rika-ceska-reprezentantka-40540019
