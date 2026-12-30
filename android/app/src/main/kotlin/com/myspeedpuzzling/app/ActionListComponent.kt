package com.myspeedpuzzling.app

import android.app.Activity
import android.graphics.Bitmap
import android.graphics.BitmapFactory
import android.util.Base64
import android.view.LayoutInflater
import android.view.View
import android.widget.ImageView
import android.widget.LinearLayout
import android.widget.TextView
import androidx.lifecycle.Lifecycle
import com.google.android.material.bottomsheet.BottomSheetBehavior
import com.google.android.material.bottomsheet.BottomSheetDialog
import com.google.android.material.color.MaterialColors
import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.navigation.destinations.HotwireDestination
import org.json.JSONException
import org.json.JSONObject

/**
 * Bridge component "action-list" (docs/design-system/action-lists.md "In the apps", web: assets/native_action_list.js; iOS
 * ActionListComponent.swift): the list behind ⋯ as Google's own sheet from the bottom, over the whole screen, bars too. The page
 * sends the lines, the reply is the number of the tapped one (none = closed without a choice) and the page clicks its own line.
 */
class ActionListComponent(
    name: String,
    private val delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {

    private var shown: BottomSheetDialog? = null

    override fun onReceive(message: Message) {
        ShellTrail.bridge(message)
        if (message.event != "open") return

        val list = ActionList.of(message.jsonData)
        val activity = delegate.destination.fragment.activity

        if (list == null || activity == null || activity.isFinishing || shown?.isShowing == true) {
            answer(null)
            return
        }

        show(activity, list)
    }

    override fun onStop() {
        // The page is left (a link from outside, another tab): nothing of it stays over the next one
        val activity = delegate.destination.fragment.activity ?: return

        // Not when the whole app only goes to the background: the sheet is still there on the way back
        if (activity.isFinishing || activity.lifecycle.currentState.isAtLeast(Lifecycle.State.STARTED)) shown?.dismiss()
    }

    private fun answer(line: Int?) {
        replyTo("open", JSONObject().put("line", line ?: JSONObject.NULL).toString())
    }

    private fun show(activity: Activity, list: ActionList) {
        val sheet = BottomSheetDialog(activity)
        val inflater = LayoutInflater.from(activity)
        val view = inflater.inflate(R.layout.msp_action_list, null)
        val lines = view.findViewById<LinearLayout>(R.id.msp_action_list_lines)
        var chosen: Int? = null

        view.findViewById<TextView>(R.id.msp_action_list_title).text = list.title
        view.findViewById<TextView>(R.id.msp_action_list_note).showWords(list.note)
        view.findViewById<ImageView>(R.id.msp_action_list_picture).let { place ->
            if (list.picture == null || SiteImages.sourceOf(list.picture) == null) place.visibility = View.GONE else load(activity, list.picture, place)
        }

        list.lines.forEachIndexed { index, line ->
            if (index > 0 && line.group != list.lines[index - 1].group) {
                lines.addView(inflater.inflate(R.layout.msp_action_list_divider, lines, false))
            }

            line.heading?.let { words ->
                lines.addView((inflater.inflate(R.layout.msp_action_list_heading, lines, false) as TextView).apply { text = words })
            }

            lines.addView(row(inflater, lines, line).apply {
                setOnClickListener {
                    chosen = index
                    sheet.dismiss()
                }
            })
        }

        // One answer, whatever closed it: a line, Back, a tap beside it, a pull down
        sheet.setOnDismissListener {
            shown = null
            answer(chosen)
        }
        sheet.setContentView(view)
        // Whole at once, however long
        sheet.behavior.skipCollapsed = true
        sheet.behavior.state = BottomSheetBehavior.STATE_EXPANDED
        sheet.show()
        shown = sheet
    }

    private fun row(inflater: LayoutInflater, lines: LinearLayout, line: ActionList.Line): View {
        val row = inflater.inflate(R.layout.msp_action_list_row, lines, false)
        val label = row.findViewById<TextView>(R.id.msp_action_list_label)
        val icon = row.findViewById<ImageView>(R.id.msp_action_list_icon)

        label.text = line.label
        row.findViewById<TextView>(R.id.msp_action_list_small).showWords(line.note)
        row.findViewById<TextView>(R.id.msp_action_list_end).showWords(line.end)
        row.findViewById<ImageView>(R.id.msp_action_list_lock).apply {
            visibility = if (line.members == null) View.GONE else View.VISIBLE
            contentDescription = line.members
        }

        if (line.chosen) {
            icon.setImageResource(R.drawable.ic_action_list_chosen)
            icon.setColorFilter(MaterialColors.getColor(icon, R.attr.mspCoral))
        } else {
            icon.setImageBitmap(pictureOf(line.icon))
        }

        if (line.danger) {
            val coral = MaterialColors.getColor(label, R.attr.mspCoralWords)
            label.setTextColor(coral)
            icon.setColorFilter(coral)
        }

        row.isSelected = line.chosen
        row.isEnabled = !line.off
        row.alpha = if (line.off) 0.38f else 1f

        return row
    }

    private fun TextView.showWords(words: String?) {
        text = words
        visibility = if (words == null) View.GONE else View.VISIBLE
    }

    private fun pictureOf(address: String?): Bitmap? = try {
        address?.substringAfter("base64,", "")?.takeIf { it.isNotEmpty() }
            ?.let { Base64.decode(it, Base64.DEFAULT) }
            ?.let { BitmapFactory.decodeByteArray(it, 0, it.size) }
    } catch (e: IllegalArgumentException) {
        null
    }

    /** The sheet does not wait for it, its place is there from the start */
    private fun load(activity: Activity, path: String, place: ImageView) {
        Thread {
            val picture = SiteImages.download(activity.cacheDir, path, "action-list")?.let { BitmapFactory.decodeFile(it.path) }
            activity.runOnUiThread { picture?.let(place::setImageBitmap) }
        }.start()
    }

    companion object {
        const val NAME = "action-list"
    }
}

/** What the page sent (JVM-tested, ActionListTest; iOS ActionList) */
data class ActionList(val title: String, val note: String?, val picture: String?, val lines: List<Line>) {
    data class Line(
        val label: String,
        val note: String?,
        val end: String?,
        /** The words for a line only members have ("Members only"), said for the lock */
        val members: String?,
        val icon: String?,
        val group: Int,
        /** The small words over its group, on the group's first line */
        val heading: String?,
        val chosen: Boolean,
        val danger: Boolean,
        val off: Boolean
    )

    companion object {
        /** null = nothing to show: no lines, or a message this version cannot read */
        fun of(json: String): ActionList? = try {
            val data = JSONObject(json)
            val lines = data.getJSONArray("lines")

            ActionList(
                title = data.optString("title"),
                note = data.words("note"),
                picture = data.words("picture"),
                lines = (0 until lines.length()).map { index ->
                    val line = lines.getJSONObject(index)

                    Line(
                        label = line.getString("label"),
                        note = line.words("note"),
                        end = line.words("end"),
                        members = line.words("members"),
                        icon = line.words("icon"),
                        group = line.optInt("group"),
                        heading = line.words("heading"),
                        chosen = line.optBoolean("chosen"),
                        danger = line.optBoolean("danger"),
                        off = line.optBoolean("off")
                    )
                }
            ).takeIf { it.lines.isNotEmpty() }
        } catch (e: JSONException) {
            null
        }

        private fun JSONObject.words(name: String): String? = if (isNull(name)) null else optString(name).ifEmpty { null }
    }
}
