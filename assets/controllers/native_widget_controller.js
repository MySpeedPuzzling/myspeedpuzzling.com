/* stimulusFetch: 'lazy' */
// Lazy: the bridge library loads only in an app that advertises `widget` (base.html.twig renders the element only for
// such a shell) - never for web visitors
import { BridgeComponent } from '@hotwired/hotwire-native-bridge';

/*
 * Hands the personal home-screen widget its token (docs/features/mobile-apps/widget.md "Personal widget", bridge
 * component `widget`, Android): signed in = the account's widget token (NativeWidgetToken, read-only, only
 * `/native/widget/me_v1.json` accepts it), signed out = none, and the shell forgets the one it had. The shell keeps it
 * only when it changed (the token is the same all day) and never logs it.
 */
export default class extends BridgeComponent {
    static component = 'widget';

    static values = { token: String, account: String };

    connect() {
        super.connect();

        // A copy, not the server's answer: a Turbo preview, or a page restored from the apps' page cache (Back) - its
        // token may be a day old and its viewer is not proven. Nothing is lost: every page loaded from the server
        // reports (a background refresh's morph does not connect this again, so a restored copy simply stays silent)
        if (document.documentElement.hasAttribute('data-turbo-preview') || document.body?.hasAttribute('data-msp-snapshot')) {
            return;
        }

        this.send('connect', {
            token: this.tokenValue || null,
            account: this.accountValue || null,
        });
    }
}
