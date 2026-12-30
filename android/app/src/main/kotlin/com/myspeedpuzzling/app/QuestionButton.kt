package com.myspeedpuzzling.app

import android.content.Context
import android.os.SystemClock
import android.webkit.JsResult
import androidx.appcompat.app.AlertDialog
import com.google.android.material.dialog.MaterialAlertDialogBuilder
import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.navigation.destinations.HotwireDestination
import org.json.JSONException
import org.json.JSONObject

/**
 * Bridge component "question-button" (docs/features/mobile-apps/native-chrome.md "The verb on Android's questions"): a JavaScript `confirm()` reaches
 * the app as its text only, and the page stands still while it is open. So the page tells the verb of its button just
 * before it asks (assets/question.js), and the dialog says "Remove" instead of "OK" - as ConfirmHints does on the iPhone.
 */
class QuestionButtonComponent(
    name: String,
    delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {
    override fun onReceive(message: Message) {
        ShellTrail.bridge(message)
        if (message.event == "asks") QuestionButton.latest = QuestionButton.parse(message.jsonData, SystemClock.elapsedRealtime())
    }

    companion object {
        const val NAME = "question-button"
    }
}

/** The verb of the question that comes next; the decisions are JVM-tested (QuestionButtonTest) */
object QuestionButton {
    /** A word older than this is not about the question being asked */
    const val MAX_AGE_MS = 3000L
    const val MAX_LENGTH = 40

    data class Hint(val question: String, val button: String, val at: Long)

    var latest: Hint? = null

    fun parse(jsonData: String, now: Long): Hint? = try {
        val data = JSONObject(jsonData)
        val button = data.optString("button").trim().take(MAX_LENGTH)
        data.optString("question").takeIf { it.isNotEmpty() && button.isNotEmpty() }?.let { Hint(it, button, now) }
    } catch (e: JSONException) {
        null
    }

    /** Null: no word, or one for another question */
    fun of(question: String, hint: Hint?, now: Long): String? =
        hint?.takeIf { it.question == question && now - it.at in 0..MAX_AGE_MS }?.button

    /** Hotwire's own dialog with the verb on its button: the verb in the dark coral, Cancel quiet beside it */
    fun ask(context: Context, question: String, result: JsResult) {
        val verb = of(question, latest, SystemClock.elapsedRealtime())
        latest = null
        val dialog = MaterialAlertDialogBuilder(context)
            .setMessage(question)
            .setNegativeButton(context.getString(dev.hotwire.core.R.string.hotwire_dialog_cancel)) { dialog, _ ->
                dialog.cancel()
                result.cancel()
            }
            .setPositiveButton(verb ?: context.getString(dev.hotwire.core.R.string.hotwire_dialog_ok)) { dialog, _ ->
                dialog.cancel()
                result.confirm()
            }
            .setCancelable(false)
            .show()
        dialog.getButton(AlertDialog.BUTTON_POSITIVE)?.setTextColor(Palette.color(context, R.attr.mspCoralWords))
        dialog.getButton(AlertDialog.BUTTON_NEGATIVE)?.setTextColor(Palette.color(context, R.attr.mspBarIcon))
    }
}
