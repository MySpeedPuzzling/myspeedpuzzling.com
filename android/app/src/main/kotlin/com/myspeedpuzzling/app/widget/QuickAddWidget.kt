package com.myspeedpuzzling.app.widget

import android.content.Context
import android.content.Intent
import androidx.compose.runtime.Composable
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.glance.ColorFilter
import androidx.glance.GlanceId
import androidx.glance.GlanceModifier
import androidx.glance.Image
import androidx.glance.ImageProvider
import androidx.glance.LocalContext
import androidx.glance.LocalSize
import androidx.glance.action.clickable
import androidx.glance.appwidget.GlanceAppWidget
import androidx.glance.appwidget.SizeMode
import androidx.glance.appwidget.action.actionStartActivity
import androidx.glance.appwidget.cornerRadius
import androidx.glance.appwidget.provideContent
import androidx.glance.background
import androidx.glance.layout.Alignment
import androidx.glance.layout.Box
import androidx.glance.layout.Column
import androidx.glance.layout.Row
import androidx.glance.layout.Spacer
import androidx.glance.layout.fillMaxHeight
import androidx.glance.layout.fillMaxSize
import androidx.glance.layout.height
import androidx.glance.layout.padding
import androidx.glance.layout.size
import androidx.glance.layout.width
import androidx.glance.semantics.contentDescription
import androidx.glance.semantics.semantics
import androidx.glance.text.FontWeight
import androidx.glance.text.Text
import androidx.glance.text.TextAlign
import androidx.glance.text.TextStyle
import androidx.glance.unit.ColorProvider
import com.myspeedpuzzling.app.AppShortcuts
import com.myspeedpuzzling.app.MainActivity
import com.myspeedpuzzling.app.R

/**
 * The quick-add widget (docs/features/mobile-apps/widget.md "Quick-add widget"): one tap to Add time, and - once it is
 * resized wide - Stopwatch and Scan. No network, no sign-in, no state: each tap is the app's quick action
 * (AppShortcuts.ACTION + EXTRA_NAME → MainActivity.openIncoming → `/native/shortcut/<name>`), so a signed-out player
 * lands on the Add tab's sign-in gate exactly as from the icon's long press.
 */
class QuickAddWidget : GlanceAppWidget() {
    // Exact: the layout follows the real size of the cell (1×1 up to a full row) - cheap, nothing is fetched
    override val sizeMode = SizeMode.Exact

    override suspend fun provideGlance(context: Context, id: GlanceId) {
        provideContent { InAppLanguage { QuickAddContent() } }
    }
}

/** The widget's actions: a subset of the app's quick actions (IncomingLinks.shortcuts), never a URL */
object QuickAddActions {
    /** [alone]: a shorter word for a widget of one action under large letters (QuickAddLayout.showsFull) */
    class Action(val name: String, val label: Int, val icon: Int, val alone: Int = label)

    val all = listOf(
        Action("add", R.string.shortcut_add_short, R.drawable.widget_ic_add, alone = R.string.quick_add_widget_add_alone),
        Action("stopwatch", R.string.shortcut_stopwatch_short, R.drawable.ic_shortcut_stopwatch),
        Action("scan", R.string.shortcut_scan_short, R.drawable.ic_shortcut_scan),
    )

    val names: List<String> get() = all.map { it.name }

    /** The same explicit intent as the quick action of that name (AppShortcuts.publish) */
    fun intent(context: Context, name: String): Intent = Intent(context, MainActivity::class.java)
        .setAction(AppShortcuts.ACTION)
        .putExtra(AppShortcuts.EXTRA_NAME, name)
        .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP)
}

/** What the widget draws at a size (dp): pure, so QuickAddWidgetTest pins it */
enum class QuickAddLayout(val actions: Int, val labels: Boolean, val stacked: Boolean) {
    /** 1×1 on a small grid: the Add time disc alone (its name for TalkBack) */
    DISC(1, labels = false, stacked = true),

    /** 1×1: the disc over "Add time" */
    DISC_LABEL(1, labels = true, stacked = true),

    /** 2×1, low: disc and "Add time" side by side */
    PILL(1, labels = true, stacked = false),

    /** A row, low: three discs */
    ROW_DISCS(3, labels = false, stacked = true),

    /** A row: three tiles, icon over name - Add time · Stopwatch · Scan */
    ROW_TILES(3, labels = true, stacked = true),
    ;

    companion object {
        val ROW_WIDTH = 200.dp
        val LABEL_HEIGHT = 76.dp
        val PILL_WIDTH = 140.dp

        /**
         * The label's size: [max] sp, smaller when the label would not fit [room] (Glance has no auto-size, and an
         * ellipsis hid "ストップウォッチ" on a 4×1 widget). A rough width: CJK ~1 em, other letters ~0.6 em.
         */
        fun labelSize(label: String, room: Dp, max: Int, fontScale: Float = 1f): Int =
            fittingSize(label, room, fontScale).coerceIn(MIN_LABEL_SIZE, max)

        /** False when even [MIN_LABEL_SIZE] would cut the label: the row then shows its three discs (named for TalkBack) */
        fun labelFits(label: String, room: Dp, fontScale: Float = 1f): Boolean = fittingSize(label, room, fontScale) >= MIN_LABEL_SIZE

        /**
         * Whether a widget of one action has room for the action's full name. At the usual letters always - the rough width
         * of [labelSize] is too careful there ("Add a solve" fits 1×1) - with larger ones only when it surely fits
         */
        fun showsFull(label: String, room: Dp, fontScale: Float): Boolean = fontScale <= USUAL_LETTERS || labelFits(label, room, fontScale)

        private const val USUAL_LETTERS = 1.15f

        /** sp is scaled by the phone's font size on top: the room is divided by it */
        private fun fittingSize(label: String, room: Dp, fontScale: Float): Int {
            val ems = label.sumOf { if (it.code >= 0x2E80) 1.0 else 0.6 }
            if (ems <= 0.0) return Int.MAX_VALUE
            return (room.value / ems / fontScale.coerceAtLeast(1f)).toInt()
        }

        const val MIN_LABEL_SIZE = 10

        fun of(width: Dp, height: Dp): QuickAddLayout = when {
            width >= ROW_WIDTH -> if (height >= LABEL_HEIGHT) ROW_TILES else ROW_DISCS
            height >= LABEL_HEIGHT -> if (width >= PILL_WIDTH) PILL else DISC_LABEL
            width >= PILL_WIDTH -> PILL
            else -> DISC
        }
    }
}

private object QuickAddLook {
    val ink = Brand.ink
    val onPrimary = ColorProvider(Color.White)
}

@Composable
private fun QuickAddContent() {
    val size = LocalSize.current
    val layout = QuickAddLayout.of(size.width, size.height)
    val actions = QuickAddActions.all.take(layout.actions)
    val tight = size.width < 90.dp || size.height < 90.dp

    Box(
        modifier = GlanceModifier
            .fillMaxSize()
            .background(ImageProvider(R.drawable.widget_background))
            .cornerRadius(22.dp)
            .padding(if (tight) 6.dp else 8.dp),
        contentAlignment = Alignment.Center,
    ) {
        if (layout.actions == 1) {
            Single(actions.first(), layout)
        } else {
            // One label size for the three tiles: the one the longest label fits; no labels when one would be cut
            val context = LocalContext.current
            val room = (size.width - 16.dp - 16.dp) / 3 - 10.dp
            val fontScale = context.resources.configuration.fontScale
            val labels = actions.map { context.getString(it.label) }
            val showLabels = layout.labels && labels.all { QuickAddLayout.labelFits(it, room, fontScale) }
            val fontSize = labels.minOf { QuickAddLayout.labelSize(it, room, max = 13, fontScale = fontScale) }
            Row(modifier = GlanceModifier.fillMaxSize(), verticalAlignment = Alignment.CenterVertically) {
                actions.forEachIndexed { index, action ->
                    if (index > 0) Spacer(GlanceModifier.width(8.dp))
                    Tile(action, primary = index == 0, labels = showLabels, fontSize = fontSize, modifier = GlanceModifier.defaultWeight().fillMaxHeight())
                }
            }
        }
    }
}

/** One action filling the widget: the whole widget is its tap target */
@Composable
private fun Single(action: QuickAddActions.Action, layout: QuickAddLayout) {
    val context = LocalContext.current
    val fontScale = context.resources.configuration.fontScale
    val full = context.getString(action.label)
    val inset = if (layout == QuickAddLayout.PILL) 16.dp + 16.dp + 44.dp + 10.dp else 16.dp + 4.dp
    val room = LocalSize.current.width - inset
    val label = if (QuickAddLayout.showsFull(full, room, fontScale)) full else context.getString(action.alone)
    var tap = GlanceModifier.fillMaxSize().cornerRadius(16.dp).clickable(actionStartActivity(QuickAddActions.intent(context, action.name)))
    // TalkBack says the full name where a shorter word, or none, is drawn
    if (!layout.labels || label != full) tap = tap.semantics { contentDescription = full }
    when (layout) {
        QuickAddLayout.PILL -> Row(modifier = tap.padding(horizontal = 8.dp), verticalAlignment = Alignment.CenterVertically, horizontalAlignment = Alignment.CenterHorizontally) {
            Disc(action, primary = true, size = 44.dp)
            Spacer(GlanceModifier.width(10.dp))
            Label(label, fontSize = QuickAddLayout.labelSize(label, room, max = 15, fontScale = fontScale))
        }
        QuickAddLayout.DISC_LABEL -> Column(modifier = tap, verticalAlignment = Alignment.CenterVertically, horizontalAlignment = Alignment.CenterHorizontally) {
            Disc(action, primary = true, size = 44.dp)
            Spacer(GlanceModifier.height(6.dp))
            Label(label, fontSize = QuickAddLayout.labelSize(label, room, max = 13, fontScale = fontScale))
        }
        else -> Box(modifier = tap, contentAlignment = Alignment.Center) {
            Disc(action, primary = true, size = 40.dp)
        }
    }
}

/** One of the row's three: a white card (a soft shadow in light mode, white on navy at night) */
@Composable
private fun Tile(action: QuickAddActions.Action, primary: Boolean, labels: Boolean, fontSize: Int, modifier: GlanceModifier) {
    val context = LocalContext.current
    val label = context.getString(action.label)
    var tile = modifier
        .background(ImageProvider(R.drawable.widget_quick_tile))
        .cornerRadius(16.dp)
        .clickable(actionStartActivity(QuickAddActions.intent(context, action.name)))
    if (!labels) tile = tile.semantics { contentDescription = label }
    Column(modifier = tile.padding(horizontal = 4.dp, vertical = 6.dp), verticalAlignment = Alignment.CenterVertically, horizontalAlignment = Alignment.CenterHorizontally) {
        Disc(action, primary, size = if (labels) 36.dp else 34.dp)
        if (labels) {
            Spacer(GlanceModifier.height(5.dp))
            Label(label, fontSize = fontSize)
        }
    }
}

/** Add time is the filled coral → indigo disc; Stopwatch and Scan a soft coral one */
@Composable
private fun Disc(action: QuickAddActions.Action, primary: Boolean, size: Dp) {
    Box(
        modifier = GlanceModifier.size(size).background(ImageProvider(if (primary) R.drawable.widget_quick_disc else R.drawable.widget_quick_disc_soft)),
        contentAlignment = Alignment.Center,
    ) {
        Image(
            provider = ImageProvider(action.icon),
            contentDescription = null,
            modifier = GlanceModifier.size(size * 0.55f),
            colorFilter = ColorFilter.tint(if (primary) QuickAddLook.onPrimary else Brand.coral),
        )
    }
}

@Composable
private fun Label(text: String, fontSize: Int) {
    Text(
        text = text,
        style = TextStyle(color = QuickAddLook.ink, fontSize = fontSize.sp, fontWeight = FontWeight.Medium, textAlign = TextAlign.Center),
        maxLines = 1,
    )
}
