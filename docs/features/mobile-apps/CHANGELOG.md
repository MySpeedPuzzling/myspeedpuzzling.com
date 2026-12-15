# Mobile apps - changelog

What changed **in the apps themselves** (`ios/`, `android/`), newest version first. Website changes reach the apps with the
normal deploy and do not belong here. How to release and how numbers work: [releasing.md](releasing.md) "Versions and
changelog".

One entry per change, in the same pull request, marked *(iOS)*, *(Android)* or *(both)*. The newest heading is the version
both apps are built with (`AppVersionTest` compares it with `ios/project.yml` and `android/app/build.gradle.kts`).

## 1.1.0 - in preparation

Not sent to Apple yet: Jan decides when (2026-12-14: "we can wait"). It was 1.0.1 until the quick-add widget came: 1.0.1
never goes out, everything below ships as 1.1.0, a new native feature (Jan, 2026-12-15).

iOS: TestFlight build 1352 (2026-12-15, still named 1.0.1, everything below but the widget). Android: closed test build 1436 (2026-12-14, still named 1.0.0).

- A second home-screen widget, "Quick add": Add time in one tap (1×1 on Android, small and lock screen on iOS), wider /
  medium with Stopwatch and Scan too *(both)* - [widget.md](widget.md) "Quick-add widget"; after build 1352, not in it
- The tab bar is easier to see (a player asked, for people with impaired sight): a coral border around the selected tab and a
  whiter, less see-through bar, readable over pictures and dark pages too; iOS 26 and newer *(iOS)* -
  [native-chrome.md](native-chrome.md) "Tab bar contrast"
- The store's own rating window after a saved result: rare, never from a button, only after four weeks with the app
  *(both)* - [review-prompt.md](review-prompt.md)
- Error reports only when the page the player was looking at was ended by iOS, not for hidden tabs *(iOS)* -
  [crash-reporting.md](crash-reporting.md)
- The bundled path configuration knows the "Add existing events" form of a series *(both)*
- The app icon on the phone shows the logo; it was an empty light square since the first build *(Android)*
- The logo on the launch screen is sharp, no longer blurry on Android 12 and newer *(Android)*
- Store page: the name "MySpeedPuzzling Puzzle Tracker" in every language but Japanese, new subtitles and keywords *(iOS;
  on Google Play since 2026-12-14)*

## 1.0.0 - App Store 2026-12-14 (build 1340), Google Play closed test since 2026-12-02

- The first version *(both)*
