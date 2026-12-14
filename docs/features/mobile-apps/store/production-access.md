# Google Play: applying for production access

Prepared 2026-12-14 (store texts and pictures: updating-listings.md). The closed test began counting on 3 December, so the 14 days are complete about **17 December 2026**. Then: Play Console →
Dashboard → *Apply for production*. Google answers by e-mail, usually within 7 days. Access is only a permission: nothing is published by it.
The release itself stays planned for 12 January 2027. Keep the closed test running until the answer arrives.

The form asks the questions below ([Play Console help](https://support.google.com/googleplay/android-developer/answer/14151465)); the wording may
differ. Every answer is under 300 characters, in case the fields are short. Refresh the numbers on the day (activity by day: `/admin/apps`).

## 1. The closed test

**How easy was it to recruit testers?** → *Easy* (the website's players volunteered).

**How did testers engage with the app?**

> About 40 players of our website tested the app, 24 to 33 of them every day since 2 December. They used it like real users: logging solve times, the
> stopwatch, photos, their puzzle collection, statistics, comments and notifications. This matches how players use our website.

**Summary of the feedback, and how it was collected**

> Testers wrote to our support e-mail and through the form in the app. They reported problems with the menu and sharing, side swipes
> that refreshed the page, the camera not opening for photos, and an empty sign-in screen. They also asked for a dark theme.

## 2. The app

**Who is the audience?**

> Adults and teenagers who do jigsaw puzzles as a hobby, from collectors who want their puzzles in order to speed puzzlers who time themselves and
> go to puzzle events. Worldwide, in six languages. Not made for children.

**What value does it give?**

> It keeps a puzzler's collection, wish list, lent puzzles and solve times in one place, shows their progress, predicts how long a puzzle will take
> and finds puzzle events. It is built on 600,000+ real solve times shared by the community.

**Expected installs in the first year** → the lowest range (the website has about 13,000 players, and only a part of them uses Android).

## 3. Ready for production

**What did you change because of the test?**

> We released new builds through the whole test: a new navigation menu, repaired sharing and photo taking, swipes that no longer refresh the page,
> no crash when returning to the app, clearer notification settings, and crash reporting for every release.

**How did you decide it is ready?**

> Testers use the app every day for their real results. The problems they reported and the crashes we saw were fixed in new builds
> during the test. Every change passes automated tests, and crash reporting shows us at once if something new breaks.

## Before the production release

- The listing with its pictures is uploaded (updating-listings.md), the old title "Jigsaw Tracker" is gone.
- Data safety matches `privacy-answers.md`.
