# The cross on the add form's chosen puzzle

Why: a player opened the add form for one puzzle and found no way to clear it or choose another (2026-12-16). Back and a
tap on the Add tab work, but nobody looks for them while the wrong puzzle is on the screen.

- **Where:** the "Selected puzzle" card of the add form when it opens for one puzzle: from a puzzle page and from a
  stopwatch, on the web and in both apps. Not on the form of an official result ("Add to my profile": it is that puzzle's
  entry) and not on the edit form, which has its own "Change puzzle" (`duplicate-results.md`, Layer 4).
- **What it does:** the empty brand and puzzle pickers take the card's place on the same page, the brand field focused. The
  time, date, photos, people, event and comment stay. The scanner and adding a new puzzle work as on the blank form.
- **Browser:** `time_form_autocomplete_controller.js` `replacePuzzle()`. Until the cross is tapped nothing is fetched
  (`optionsOnDemand`, no brand list). If the browser restores another puzzle into the hidden field than the one on the card,
  the pickers open by themselves: the form never shows one puzzle and saves another.
- **Server:** `PuzzleAddController` drops the URL's puzzle as soon as another one is sent, so every check and a refused
  submit's page use the one sent. Form type, messages and handlers are untouched; the form still posts to its own URL.
- **Kill switch:** `ADD_FORM_CHANGE_PUZZLE` (`feature_flags.md`).
- **Tests:** `PuzzleAddChangePuzzleTest` (pages and saves), `AddFormListsScriptTest` (the real pickers in jsdom).
