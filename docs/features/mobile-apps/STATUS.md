# Mobile apps - status

The record of progress. Decisions and phases: [README.md](README.md).

## Jan's to-dos (long lead time first)

- [ ] Google Play Console personal developer account ($25) + identity verification
- [ ] Recruit 15+ Android testers (Google accounts) for the 14-day closed test
- [ ] Decide EU trader disclosure (address/phone public in both stores; Apple accepts a P.O. box for individuals)
- [ ] Xcode: `sudo xcode-select -s /Applications/Xcode.app/Contents/Developer && sudo xcodebuild -license accept && xcodebuild -runFirstLaunch && xcodebuild -downloadPlatform iOS`
- [ ] Confirm app id `com.myspeedpuzzling.app` (permanent on both stores)
- [ ] Later: App Store Connect API key (for CI uploads), Play service account JSON (for CI uploads)

## Phase 0 - prep

- [x] Research A (prototype audit), B (shell approach), C (store policy + payments), V (verification) - 2026-12-01
- [x] Decisions D1-D10 - 2026-12-01
- [ ] JDK 21 + Android command-line tools + emulator
- [ ] Remove the prototype (D2), generate the migration dropping `membership.platform` (Jan runs it)

## Phase 1 - walking skeleton

- [ ] Server endpoints
- [ ] iOS shell on simulator
- [ ] Android shell on emulator
- [ ] Hotwire iOS #274 / #276 checked against our forms

## Later phases

See README.md phases 2-7.
