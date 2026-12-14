package com.myspeedpuzzling.app

import androidx.lifecycle.Lifecycle
import com.google.android.play.core.review.ReviewManagerFactory
import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.navigation.destinations.HotwireDestination

/**
 * Bridge component "review-prompt" (docs/features/mobile-apps/review-prompt.md, web: native_review_prompt_controller.js):
 * asks for Google Play's own rating window after a saved result. Play decides whether it shows (its own quota) and never
 * tells - so there is no reply, and a failure is silent. The page decides the moment, never a button.
 */
class ReviewPromptComponent(
    name: String,
    private val delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {

    override fun onReceive(message: Message) {
        ShellTrail.bridge(message)
        if (message.event != "ask") return

        val fragment = delegate.destination.fragment
        val activity = fragment.activity ?: return
        val manager = ReviewManagerFactory.create(activity)

        manager.requestReviewFlow().addOnCompleteListener { request ->
            // The answer comes from Play a moment later: only while this page is still the one on the screen
            if (!request.isSuccessful || activity.isFinishing || !fragment.lifecycle.currentState.isAtLeast(Lifecycle.State.RESUMED)) {
                return@addOnCompleteListener
            }

            manager.launchReviewFlow(activity, request.result)
        }
    }

    companion object {
        const val NAME = "review-prompt"
    }
}
