package com.myspeedpuzzling.app

import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.navigation.destinations.HotwireDestination

/**
 * Advertises, by its name in the user agent's `bridge-components: [...]`, that this shell can receive the social
 * sign-in's claimed https callback (social-sign-in.md, "Callback policy"). Registered only when the browser has Auth Tab
 * at app start (MspApplication). Handles no message - SocialSignInComponent does the work.
 */
class SocialSignInHttpsCapability(
    name: String,
    delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {
    override fun onReceive(message: Message) {}

    companion object {
        const val NAME = "social-sign-in-https"
    }
}
