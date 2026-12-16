---
paths:
  - "src/Controller/ResultPicture/**"
  - "src/Services/ResultPicture/**"
  - "src/Message/AddPhotoToResult.php"
  - "src/MessageHandler/AddPhotoToResultHandler.php"
  - "src/Message/AppendResultPhoto.php"
  - "src/MessageHandler/AppendResultPhotoHandler.php"
  - "src/Message/KeepSharedPicture.php"
  - "src/MessageHandler/KeepSharedPictureHandler.php"
  - "templates/result_picture/**"
  - "assets/result_picture/**"
  - "assets/controllers/result_picture_controller.js"
  - "assets/styles/_result-picture.scss"
  - "tests/Controller/ResultPicture/**"
  - "tests/result-picture-harness.mjs"
  - "docs/features/result-picture.md"
---

# "Create your picture" (result picture editor, shipped 2026-12-16)

Design of record: `docs/features/result-picture.md`. Opened from the result page's main button; the share sheet
(`result_social_share`) stays as it is and is the way on when anything here breaks.

- Free for everybody; only the prediction is for members (locked chip, its numbers never in a free player's page; nothing
  about it in an app that sells no membership: `sells_membership()`).
- Drawn in the browser (`assets/result_picture/engine.js`). **The script has no words of its own**: every text comes from
  `ResultPictureFacts` (`result_picture.draw.*`) or the template's `texts`, in 6 languages. Data goes into `textContent` or
  the canvas, never into `innerHTML`.
- Pictures are loaded from `result_picture_source` (this site) - never from the image host: the canvas would be locked.
- The installed apps share only a path of this site without cookies: `SharedPictures` keeps the picture 30 min under
  `tmp-uploads/shared-pictures/` (pruned with `PhotoStash`), redrawn by Imagick, behind a signed address.
- A new photo joins the result through `AddPhotoToResult` → `AppendResultPhoto` (append only, at most
  `ResultPhoto::MAX_PHOTOS`) **after** the picture is out. Never use `ArrangeResultPhotos` for it: it deletes what is not in
  its list.
- `result_picture` is in `FULL_SCREEN_STORY_ROUTES` (apps) and `QUIET_ROUTES` (no announcement windows).
- A new style or fact: draw it in the engine, add its name to the template's `texts` and to all 6 languages;
  `ResultPictureScriptTest` draws every style.
