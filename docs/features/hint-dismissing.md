# Hint Dismissing

Allows logged-in users to permanently dismiss informational banners (hints) shown on specific pages. Once dismissed, the hint is never shown again for that user.

## How it works

1. **Server-side check**: Each page controller queries `IsHintDismissed` to decide whether to show the hint
2. **Frontend**: The hint banner uses the `dismiss-hint` Stimulus controller. Clicking the close button sends a POST to the `dismiss_hint` route and removes the element from the DOM
3. **Backend**: `DismissHintController` validates the hint type and dispatches a `DismissHint` message
4. **Persistence**: `DismissHintHandler` creates a `DismissedHint` entity (idempotent via unique constraint on player + type)

## Adding a new hint

1. Add a case to `src/Value/HintType.php`
2. In the page controller, query `IsHintDismissed` and pass the result to the template
3. In the template, wrap the banner with the Stimulus controller:

```twig
{% if not hint_dismissed %}
    <div
        class="alert alert-info small mb-3 d-flex align-items-start"
        {{ stimulus_controller('dismiss-hint', {
            url: path('dismiss_hint'),
            type: 'your_hint_type',
        }) }}
    >
        <div class="flex-grow-1">
            Your hint message here
        </div>
        {% if logged_user.profile is not null %}
            <button type="button" class="btn-close ms-2 flex-shrink-0" aria-label="Close" {{ stimulus_action('dismiss-hint', 'dismiss') }}></button>
        {% endif %}
    </div>
{% endif %}
```

## Key files

| File | Purpose |
|------|---------|
| `assets/controllers/dismiss_hint_controller.js` | Stimulus controller — sends POST and removes element |
| `src/Controller/DismissHintController.php` | Route handler (POST, returns 204) |
| `src/Value/HintType.php` | Enum of all hint types |
| `src/Entity/DismissedHint.php` | Entity (unique constraint on player + type) |
| `src/Message/DismissHint.php` | Command message |
| `src/MessageHandler/DismissHintHandler.php` | Persists dismissal (idempotent) |
| `src/Query/IsHintDismissed.php` | Query to check if a hint was dismissed |

## Current hint types

| Type | Page | Alert style |
|------|------|-------------|
| `marketplace_disclaimer` | Marketplace, the first of its notices | Tip (`_notice.html.twig`); a guest sees it without × |
| `marketplace_settings_checklist` | Marketplace, a member without a currency or shipping countries (`sell-swap/_settings_notice.html.twig`) | Tip |
| `marketplace_at_events` | Marketplace and the own sell/swap list (`marketplace/_events_notice.html.twig`), the last of their notices | Tip |
| `feature_requests_intro` | Feature requests list | `alert-info` |
| `guide_statistics_seen`, `guide_leaderboard_seen` | Not banners - "opened from the Getting started guide" flags written by the `mark-seen` Stimulus controller | - |
| `getting_started_checklist` | Hub ("Getting started" card, newcomers only) | Checklist card - also dismissed by `HubController` itself once every step is done, see `getting-started-guide.md` |
| `players_country_nudge` | Players page + the player's own profile ("Add your country", only while the player has no country; `Players:CountryNudge` component) | Notice with a country select - see `players-page/README.md` |
| `profile_completion` | The player's own profile ("Add your time zone", only while it is missing; the profile's one notice, after Getting started and the country) | Notice with a button to the edit-profile field - see `player-timezone.md` |
| `collection_barcodes` | The owner's puzzle library ("N puzzles in your collection have no barcode yet", `Collections:BarcodesHint`, only while > 0) | Tip - see `puzzles-needing-improvement.md` "Scan the barcodes of your puzzles" |
| `achievements_explainer` | Achievements reference (`badges_overview`, "How achievements work") | Collapsible hint (below) |

Note: `marketplace_settings_checklist` is only dismissable in the marketplace. On the own sell/swap list the same notice stays until the settings are there. Both pages show one notice at a time (`MarketplaceController`, `SellSwapListDetailController`; `OneNoticeOnSellingPagesTest` walks the order).

## Collapsible hints (hide, then open again)

For an explanation people may want to read again (first used for "How achievements work" on the achievements
reference, 2026-10-11): a `<details>` that is open until the reader hides it, then only its summary line stays - a tap
opens it again. `assets/controllers/collapsible_hint_controller.js`:

- signed in: "hide" posts to `dismiss_hint` like a normal hint; the page renders the `<details>` without `open` when
  `IsHintDismissed` says so;
- guests: the browser remembers it (`localStorage`, key `hint-hidden:<type>`), so the guest page stays the same for
  everybody and cacheable.

```twig
{% embed '_fold.html.twig' with {fold: {
    title: …, card: true, open: not dismissed,
    attr: stimulus_controller('collapsible-hint', {url: path('dismiss_hint'), type: 'your_hint_type', signedIn: logged_in}).toArray(),
}} %}{% block body %}
    …
    <button type="button" {{ stimulus_action('collapsible-hint', 'hide') }}>…</button>
{% endblock %}{% endembed %}
```
