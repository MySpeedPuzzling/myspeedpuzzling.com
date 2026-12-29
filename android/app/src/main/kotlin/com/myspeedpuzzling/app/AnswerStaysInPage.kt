package com.myspeedpuzzling.app

import android.content.Context
import android.util.Log
import java.io.IOException

/**
 * The page a form leads to stays in the web view (docs/features/mobile-apps/native-chrome.md "The answer stays in the page"):
 * Hotwire's script would send its whole text through the app's main thread and back. Our lines ([ASSET]) go into that script
 * when Hotwire puts it into a page ([MspWebView]) - before it registers itself with Turbo, so underneath the website's own
 * wrapper. A Hotwire whose script looks different gets it untouched; AnswerStaysInPageTest fails then.
 */
object AnswerStaysInPage {
    const val ASSET = "js/answer_stays_in_page.js"

    /** The line of Hotwire's turbo.js after which its adapter exists */
    const val ADAPTER_MADE = "window.turboNative = new TurboNative()"

    /** [script] is anything a web view runs: only Hotwire's own script is changed */
    fun into(script: String, ours: () -> String?): String {
        // What else runs is short, or, from Hotwire, a page's text: not searched
        if (script.length > LONGEST_SCRIPT || !script.contains(ADAPTER_MADE)) return script
        val lines = ours() ?: return script

        return script.replaceFirst(ADAPTER_MADE, "$ADAPTER_MADE;\n$lines\n;")
    }

    fun read(context: Context): String? = try {
        context.assets.open(ASSET).bufferedReader().use { it.readText() }
    } catch (e: IOException) {
        Log.w("AnswerStaysInPage", "our script is missing", e)
        null
    }

    private const val LONGEST_SCRIPT = 100_000
}
