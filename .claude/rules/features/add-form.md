---
paths:
  - "templates/_solving_time_form.html.twig"
  - "templates/puzzle_add*"
  - "templates/edit-time*"
  - "src/Controller/PuzzleAddController.php"
  - "src/Controller/AddForm*"
  - "src/Controller/*Hint*Controller.php"
  - "src/FormType/PuzzleAddFormType.php"
  - "src/**/*AddForm*"
  - "src/**/*EventDay*"
  - "src/**/*BrandChoices*"
  - "src/**/*CompetitionChoices*"
  - "assets/controllers/time_form_autocomplete_controller.js"
  - "assets/controllers/competition_picker_controller.js"
  - "assets/controllers/event_day_hint_controller.js"
  - "assets/controllers/brand_picker_controller.js"
  - "assets/tom_select_create_option.js"
  - "docs/features/event-day-hint.md"
---

# The add/edit-result form: pickers, lists and hints

Loaded automatically when you read or edit the add/edit-time form, its pickers and the hints it shows while it is filled
in (split off `results.md`, which keeps the save paths: pairs and teams, first tries, duplicates, photos, unfinished
results). **The add form must never break**: every part here is additive, fails open, has a kill switch and leaves the
add messages, handlers and `PuzzleAddFormType` untouched; browser-test the form before merging a change here. Each
entry is the as-built summary; its doc under `docs/features/` is the design of record.

- **The add form's brand + event lists load after the page** (add-form speed, 2026-12): the page carries only the option each picker opens with (`BrandChoicesBuilder::selected()`, `CompetitionChoices::lazySelectedOptions()` - nothing and no statement for an empty field); the lists come from `add_form_brands` / `add_form_competitions` (`AddFormBrandsController`: ETag = the brand list's fingerprint + format + release (no clock: counts may lag, cosmetic), 304 = one statement; `AddFormCompetitionsController`: ETag of the answer; both private no-cache, signed-in only), fetched in `connect()` of `time_form_autocomplete_controller.js` / `competition_picker_controller.js` - only when the input carries `data-brand-options-url` / `data-competition-options-url` (the add form; edit-time, add-to-round, wizards embed as before). Arrival only adds (no clear, no change event), a brand typed before it is created at once (as a typed new brand always was) and swapped for the brand it names once the list is here **only while nothing depends on it** - no brand search text, no puzzle chosen or typed, no new-puzzle field filled, no other field focused - and then silently (`_replaceTypedBrand()`, like `pickFound()`: no change event, puzzles loaded without opening the picker); otherwise it stays as typed (the server matches exact names) and **"Did you mean Ravensburger?"** is offered under the field (`_suggestBrand()`, also for a refused submit's typed brand; one tap = the brand set silently, a typed puzzle kept as new unless exactly ONE puzzle of the brand has exactly that name (trim + lowercase, accents kept; two of that name never chosen between, not even by pieces) and, with pieces filled in, has that many pieces; filled new-puzzle fields stay shown; focus untouched; the box fills an always-present polite `role=status` region; "Keep …" dismisses; 6 locales `forms.brand_did_you_mean` / `forms.brand_keep_typed`). **The player's input is never changed behind their back** (review of #589), a failed fetch keeps the form working and is asked again on the next focus, a browser-restored brand or a refused submit's typed brand keeps a stand-in option (always, also when the list came first, and on every form - add to round and the wizards too; the restored one is named "Chosen brand" if the list fails); a scan finding several brands offers them at once; a list request without an answer is given up after 10 s, a slow body after 60 s in all (a spinner in the open picker meanwhile); `disconnect()` aborts it. Kill switch `ADD_FORM_LISTS_AFTER_PAGE` (0 = both lists in the page again). A refused save's picked puzzle shows by name before its brand's puzzles come: the page carries its option (`SearchPuzzle::oneOfBrand()` = the list's row and gates, `chosen-puzzle` value). The brand list was ~0.9 MB of the ~1.2 MB form. Guards: `AddFormPickerListsTest`, `AddFormListsScriptTest` (jsdom harness), `PuzzleAddPageQueryBudgetTest`
- **"Add as a new brand / puzzle" is the last row** (Jan, 2026-12-04): on top it was the easy tap that made duplicates. `realMatchesFirst()` (`assets/tom_select_create_option.js`) on the add form's brand + puzzle (`time_form_autocomplete_controller.js`, also add-to-round and the event/league wizards), "Suggest a change"'s brand (`brand_picker_controller.js`) and multiscan quick-add's brand: real matches first, the first highlighted (Enter picks it), the card last and sticky at the bottom of the list (`ts-create-last`, so it is always in view; the highlighted row is scrolled clear of it), the only row without a match; Enter right after typing first builds the list of the typed text (Tom Select waits 300 ms), so a quick "flower⏎" picks a Flower puzzle. Create flow unchanged; the collection, guest and artist create rows are not touched. `TomSelectCreateOptionScriptTest` (jsdom)
- **The add form's artist step** (`.claude/rules/features/artists.md` P3): a new puzzle's artists are plain `puzzle_artists[]` values under Brand code, saved after the result by `AddFormArtists::saveSubmitted()` - the controller's last step on both paths (after the custom fields), never throws, kill switch `ARTISTS_IN_ADD_FORM`; the add messages, handlers and `PuzzleAddFormType` untouched
- **"When was it?" (event day in the add/edit form, 2026-12-11)**: `docs/features/event-day-hint.md` — under the event picker the form offers the event's day for the puzzle when it is earlier than the form's date ("Use <day>" sets the date via flatpickr, "Keep my date" hides it); day = a revealed round of the event with the puzzle (series pick: only the edition matched by its puzzle) in the player's zone (saved, else the browser's, else the round's; `start_time_known = false` = its own local day), else the event's single day, else the day ≥ 2 other players' results there carry (≥ half, never the player's own). `EventDayHint::forPick()` (never throws) + `GetEventDayFacts` (public events/series only), endpoint `solving_time_event_day_hint` (private, no-store), `event_day_hint_controller.js` on the competition card (fail-open, changes the date only on a tap). Kill switch `EVENT_DAY_HINT`; add messages, handlers and form type untouched
