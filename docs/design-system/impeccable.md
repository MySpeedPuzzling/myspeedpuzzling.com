# Working with Impeccable

[Impeccable](https://impeccable.style/docs/) is the design skill installed in Claude Code. It gives us three things: a record
of who the product is for and how it looks, commands for one kind of design work at a time, and a detector that checks UI
files after every edit.

## What is set up

| File | What it does |
|---|---|
| `PRODUCT.md` | who comes first, what the product is, what never changes. No looks. |
| `DESIGN.md` | the standard for screens in short: colours, type, corners, shadows, one rule per component, do's and don'ts |
| `docs/design-system/<component>.md` | the rest of each component: sizes, states, exceptions, platforms ([index](README.md)) |
| `.impeccable/config.json` | the detector's settings and its agreed exceptions, each with a reason |
| `.impeccable/design.json` | shadows, motion, breakpoints and component samples for the tool's own panel |
| `.impeccable/critique/ignore.md` | decisions a review must not raise again |

The hook itself is installed for the user (`~/.claude/settings.json`), so it runs in every worktree. It says nothing when an
edit is clean (`hook.quiet`), names clear mistakes at once (contrast, tiny text, missing pictures) and the taste rules once at
the end of a turn. **Twig files are checked only because `detector.extensions` lists `.html.twig`.** Sizes, corners
and colours outside `DESIGN.md` are listed only by `detect`, never by the hook.

## Nobody has to type a command

`.claude/rules/frontend.md` "Design work" loads by itself with any template or stylesheet and tells the session what to do by
the size of the change. The table says which part of the skill fits; a session uses it on its own.

## Which part when

| Situation | Part of the skill |
|---|---|
| A new screen or a bigger change, before any code | `/impeccable shape <feature>` - questions, then a short brief to agree on |
| "This page feels cluttered" | `/impeccable distill <page>` |
| Texts are long, unclear or sound generated | `/impeccable clarify <page>` (the words, then all 6 locales) |
| Before a redesign: what is actually wrong? | `/impeccable critique <url or template>` |
| Before merging a visible change | `/impeccable polish <page>` |
| Long German texts, empty / error states, huge accounts | `/impeccable harden <page>` |
| Contrast, keyboard, phone widths | `/impeccable audit <page>` |

Rarely right for us: `bolder`, `overdrive`, `colorize`, `delight` (they add; our usual problem is too much) - fine for a
landing page or a celebration. `live` writes a script into `base.html.twig`: only in a worktree of its own, never committed.

## The loop for a visible change

1. Read `PRODUCT.md`, `DESIGN.md`, the page of every component you touch ([index](README.md)) and the area's rule file. Look for the
   shared partial.
2. Bigger than a tweak: `shape`, and agree on the brief. The choices show the web, iOS and Android.
3. Build with real content.
4. **Look at the rendered page.** The scan of a template cannot see our stylesheet, the page scan can:

   ```bash
   IMP=~/.claude/skills/impeccable/scripts/impeccable
   $IMP detect --viewport 390x844 http://localhost:8080/en/puzzle    # about 6 s
   $IMP shot http://localhost:8080/en/puzzle --viewport 390x844,1280x800 --out <scratch folder>
   ```

   Both open the page as a guest. Pages behind the sign-in: a browser that is signed in on dev.
5. Fix what is real in the lines you touched. An old finding elsewhere is no reason to widen the PR.
6. A look changed: before / after pictures in the PR, and it waits for Jan's yes ([page-review.md](page-review.md)).

## Exceptions

A false alarm gets the narrowest exception, with the reason:

```bash
$IMP hooks ignore-value <rule> "<value or *>" --file <template> --reason "<who decided: evidence>"
```

Switching off a whole rule or a whole file is Jan's decision. A real problem is fixed or left standing with one line why,
never silenced.

## Where it does not decide

- Our own rules win: `DESIGN.md`, the components' pages, `.claude/rules/`, Jan's decisions in the feature docs.
- The apps' native parts (Swift, Kotlin): the detector does not read them. `adapt` and `audit` have native versions.
- A clean scan is not a good design.

## Upkeep

`DESIGN.md` changes when a rule changes, a component's page when its look does, in the same PR. `DESIGN.md` stays short enough to read in
one go: a rule is one to three sentences, a size or an exception goes to the page. Then `.impeccable/design.json` follows. `/impeccable doctor` tells when the files and the tool drift
apart (known and fine: it asks whether the platform should be `android`; no - the shells show the website).
