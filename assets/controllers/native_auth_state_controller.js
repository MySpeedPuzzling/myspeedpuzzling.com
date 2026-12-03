/* stimulusFetch: 'lazy' */
// Lazy: the bridge library loads only in an app that advertises `auth-state` (base.html.twig renders the element only
// for such a shell) - never for web visitors
import { BridgeComponent } from '@hotwired/hotwire-native-bridge';

/*
 * Tells the shell whether this page was rendered signed in (docs/features/mobile-apps/native-chrome.md, bridge
 * component `auth-state`) and as whom. Every app tab keeps its own WebView: when the answer differs from what the shell heard
 * last, the shell starts every OTHER tab over from its start URL, so after signing out no tab keeps the old account's
 * pages, and after signing in no tab keeps a guest page. The tab that reported it is already right (sign-out lands on
 * `native_signed_out`, a sign-in refreshes the screen under the closed modal).
 */
export default class extends BridgeComponent {
    static component = 'auth-state';

    static values = { signedIn: Boolean, account: String, avatar: String, initials: String };

    connect() {
        super.connect();
        // `account` (the player's id, empty for a guest) lets a shell also notice a switch to another account - the
        // e-mailed sign-in link of someone else's address signs in without signing out first. Old shells ignore it.
        // `avatar` / `initials`: the Profile tab's icon in shells with the top bar (TopBarCapability) - never part of
        // the change test (a new picture must not start the tabs over)
        this.send('connect', {
            signedIn: this.signedInValue,
            account: this.accountValue,
            avatar: this.avatarValue || null,
            initials: this.initialsValue || null,
        });
    }
}
