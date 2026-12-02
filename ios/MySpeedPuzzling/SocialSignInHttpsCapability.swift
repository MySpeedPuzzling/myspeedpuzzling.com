import HotwireNative

/// Advertises, by its name in the user agent's `bridge-components: [...]`, that this shell can receive the social
/// sign-in's claimed https callback (social-sign-in.md, "Callback policy"): the server asks only such shells for https
/// (NativeAuthCallbackPolicy::HTTPS_BRIDGE_COMPONENT) and can later refuse the custom scheme for them. It handles no
/// message - SocialSignInComponent does the work.
final class SocialSignInHttpsCapability: BridgeComponent {
    override class var name: String { "social-sign-in-https" }

    override func onReceive(message: Message) {}
}
