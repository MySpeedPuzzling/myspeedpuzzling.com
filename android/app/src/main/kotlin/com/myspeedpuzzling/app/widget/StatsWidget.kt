package com.myspeedpuzzling.app.widget

import android.content.Context
import android.graphics.Paint
import android.graphics.Typeface
import androidx.compose.runtime.Composable
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.TextUnit
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.datastore.preferences.core.stringPreferencesKey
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
import androidx.glance.currentState
import androidx.glance.layout.Alignment
import androidx.glance.layout.Box
import androidx.glance.layout.Column
import androidx.glance.layout.ContentScale
import androidx.glance.layout.Row
import androidx.glance.layout.Spacer
import androidx.glance.layout.fillMaxHeight
import androidx.glance.layout.fillMaxSize
import androidx.glance.layout.fillMaxWidth
import androidx.glance.layout.height
import androidx.glance.layout.padding
import androidx.glance.layout.size
import androidx.glance.layout.width
import androidx.glance.semantics.contentDescription
import androidx.glance.semantics.semantics
import androidx.glance.state.PreferencesGlanceStateDefinition
import androidx.glance.text.FontWeight
import androidx.glance.text.Text
import androidx.glance.text.TextStyle
import androidx.glance.unit.ColorProvider
import com.myspeedpuzzling.app.R
import java.time.LocalDate
import java.util.Locale

/**
 * "My puzzling" (docs/features/mobile-apps/widget.md "My puzzling"): the player's running month or year - puzzles solved,
 * pieces, time, and for members their streak and active days. Without a membership those are simply not there: no lock
 * and nothing to buy on a widget. Draws what CommunityWidgetWorker stored; never fetches, never schedules.
 */
class StatsWidget : GlanceAppWidget() {
    // Exact: the calendar and the bars are drawn to the widget's real size
    override val sizeMode = SizeMode.Exact

    override val stateDefinition = PreferencesGlanceStateDefinition

    override suspend fun provideGlance(context: Context, id: GlanceId) {
        val auth = WidgetAuthStore(context)
        val storedPersonal = auth.personalJson()
        val storedSignedIn = auth.token() != null
        provideContent {
            InAppLanguage {
                // Written by the worker at midnight: a running session draws again with the new day
                currentState(DAY_KEY)
                val period = StatsPeriod.fromKey(currentState(PERIOD_KEY))
                val json = (currentState(CommunityWidget.PERSONAL_KEY) ?: storedPersonal)?.ifEmpty { null }
                val today = LocalDate.now()
                val stats = json?.let(PersonalSnapshot::parse)?.stats
                StatsContent(period, stats?.let { StatsView.of(it, period, today) }, currentState(CommunityWidget.SIGNED_IN_KEY) ?: storedSignedIn, today)
            }
        }
    }

    companion object {
        val PERIOD_KEY = stringPreferencesKey("period")

        /** The phone's date the widget was last drawn for (WidgetMidnightWorker) */
        val DAY_KEY = stringPreferencesKey("day")
    }
}

/** Texts of the numbers, and a size at which each fits its room: Glance has no auto-size and an ellipsis hides a number */
private class StatsTexts(val context: Context) {
    private val resources = context.resources
    private val fontScale = resources.configuration.fontScale

    fun size(text: String, room: Dp, max: Int, bold: Boolean = true): TextUnit {
        val paint = Paint().apply {
            textSize = 100f
            typeface = if (bold) Typeface.DEFAULT_BOLD else Typeface.DEFAULT
        }
        return StatsTextSize.fitting(paint.measureText(text) / 100f, room.value, max.toFloat(), fontScale).sp
    }

    /** A sentence over several lines: limited like the numbers, so that a large font never pushes its end out */
    fun sentence(size: Int): TextUnit = StatsTextSize.fitting(0f, 0f, size.toFloat(), fontScale).sp

    fun solved(view: StatsView): String = resources.getQuantityString(R.plurals.stats_solved, view.solved)
    fun streak(days: Int): String = resources.getQuantityString(R.plurals.stats_streak, days, number(days.toLong()))
    fun longest(days: Int): String = resources.getQuantityString(R.plurals.stats_longest, days, number(days.toLong()))
    fun pieces(view: StatsView): String = context.getString(R.string.stats_pieces_count, number(view.pieces))

    /** "42 min", "17 h 5 min", from a hundred hours on "225 h" */
    fun time(seconds: Long): String {
        val minutes = seconds / 60
        val hours = minutes / 60
        return when {
            hours == 0L -> context.getString(R.string.stats_minutes, number(minutes))
            hours >= 100 || minutes % 60 == 0L -> context.getString(R.string.stats_hours, number(hours))
            else -> context.getString(R.string.stats_hours_minutes, number(hours), number(minutes % 60))
        }
    }

    /** "December" or "2026" - the payload's own period */
    fun title(view: StatsView): String = if (view.period == StatsPeriod.MONTH) WidgetFormat.monthName(view.key) ?: view.key else view.key

    fun emptyLine(view: StatsView): String = context.getString(if (view.period == StatsPeriod.MONTH) R.string.stats_empty_month else R.string.stats_empty_year)

    /** The whole widget in one sentence for TalkBack - the calendar and the bars are pictures */
    fun description(view: StatsView): String = buildList {
        add(context.getString(R.string.stats_widget_name))
        add(title(view))
        if (view.empty) {
            add(emptyLine(view))
        } else {
            add(number(view.solved.toLong()) + " " + solved(view))
            add(pieces(view))
            add(time(view.seconds))
        }
        if (view.period == StatsPeriod.MONTH && !view.activity.isNullOrEmpty()) {
            add(resources.getQuantityString(R.plurals.stats_active_days, view.activity.size, number(view.activity.size.toLong())))
        }
        if (view.streak > 0) add(streak(view.streak))
        if (view.longest > 0) add(longest(view.longest))
    }.joinToString(", ")
}

private val PADDING = 14.dp
private val GAP = 10.dp

@Composable
private fun StatsContent(period: StatsPeriod, view: StatsView?, signedIn: Boolean, today: LocalDate) {
    val context = LocalContext.current
    val size = LocalSize.current
    val texts = StatsTexts(context)
    val low = size.height < StatsLayout.LINE_HEIGHT.dp
    val vertical = if (low) 8.dp else PADDING
    val width = size.width - PADDING * 2
    val height = size.height - vertical * 2
    var box = GlanceModifier
        .fillMaxSize()
        .background(ImageProvider(R.drawable.widget_background))
        .cornerRadius(22.dp)
        .clickable(actionStartActivity(CommunityWidgetIntents.openTab(context, WidgetMode.ME.tab, WidgetMode.ME.key, period.key)))
    if (signedIn && view != null) box = box.semantics { contentDescription = texts.description(view) }
    Box(modifier = box.padding(horizontal = PADDING, vertical = vertical), contentAlignment = if (low) Alignment.CenterStart else Alignment.TopStart) {
        when {
            !signedIn -> Note(texts, context.getString(R.string.widget_sign_in), width, height)
            view == null -> Note(texts, context.getString(R.string.widget_loading), width, height)
            view.empty && view.activity == null && view.longest == 0 && height >= MESSAGE_FROM -> Message(texts, texts.title(view), texts.emptyLine(view), width, height)
            else -> when (StatsLayout.of(size.width.value, size.height.value)) {
                StatsLayout.LINE -> Line(texts, view, width, height)
                StatsLayout.NARROW -> Narrow(texts, view, width, height, today)
                StatsLayout.WIDE_LOW -> WideLow(texts, view, width, height, today)
                StatsLayout.WIDE_TALL -> WideTall(texts, view, width, height, today)
            }
        }
    }
}

/** Signed out or nothing fetched yet: one line, nothing of a previous account */
@Composable
private fun Note(texts: StatsTexts, text: String, width: Dp, height: Dp) {
    if (height >= MESSAGE_FROM) {
        Message(texts, texts.context.getString(R.string.stats_widget_name), text, width, height)
        return
    }
    Column(modifier = GlanceModifier.fillMaxWidth()) {
        if (height >= 76.dp) {
            Header(texts, texts.context.getString(R.string.stats_widget_name), width)
            Spacer(GlanceModifier.height(8.dp))
        }
        Text(text = text, style = TextStyle(color = Brand.ink, fontSize = texts.sentence(if (height < 76.dp) 12 else 13), fontWeight = FontWeight.Medium), maxLines = if (height < 52.dp) 2 else 6)
    }
}

/** Nothing to count yet: the stopwatch and one sentence in the middle, larger in a larger widget - never an empty area */
@Composable
private fun Message(texts: StatsTexts, title: String, text: String, width: Dp, height: Dp) {
    val large = width >= 220.dp && height >= 230.dp
    Column(modifier = GlanceModifier.fillMaxSize()) {
        Header(texts, title, width)
        Spacer(GlanceModifier.defaultWeight())
        Image(provider = ImageProvider(R.drawable.widget_mark), contentDescription = null, modifier = GlanceModifier.size(if (large) 72.dp else 40.dp))
        Spacer(GlanceModifier.height(8.dp))
        Words(text, texts.sentence(if (large) 22 else if (width >= 220.dp) 17 else 14), weight = FontWeight.Bold, lines = 5)
        Spacer(GlanceModifier.defaultWeight())
    }
}

@Composable
private fun Header(texts: StatsTexts, title: String, width: Dp, modifier: GlanceModifier = GlanceModifier) {
    val text = title.uppercase(Locale.getDefault())
    Row(modifier = modifier, verticalAlignment = Alignment.CenterVertically) {
        Image(provider = ImageProvider(R.drawable.widget_mark), contentDescription = null, modifier = GlanceModifier.size(18.dp))
        Spacer(GlanceModifier.width(6.dp))
        Words(text, texts.size(text, width - 24.dp, 11), Brand.secondary, FontWeight.Bold)
    }
}

@Composable
private fun Words(text: String, size: TextUnit, color: ColorProvider = Brand.ink, weight: FontWeight = FontWeight.Medium, lines: Int = 1) {
    Text(text = text, style = TextStyle(color = color, fontSize = size, fontWeight = weight), maxLines = lines)
}

/** The number and what it counts; nothing in the period yet = a friendly line instead of a zero */
@Composable
private fun Solved(texts: StatsTexts, view: StatsView, width: Dp, size: Int) {
    if (view.empty) {
        Words(texts.emptyLine(view), texts.sentence(if (size > 36) 17 else 14), lines = 4)
        return
    }
    Column { Number(texts, view, width, size, 13) }
}

@Composable
private fun Number(texts: StatsTexts, view: StatsView, width: Dp, size: Int, labelSize: Int) {
    val count = number(view.solved.toLong())
    val label = texts.solved(view)
    Words(count, texts.size(count, width, size), Brand.number, FontWeight.Bold)
    Words(label, texts.size(label, width, labelSize))
}

/** 2×1 up to a full row: the solved number, the streak in the corner, pieces and time once there is the width */
@Composable
private fun Line(texts: StatsTexts, view: StatsView, width: Dp, height: Dp) {
    val wide = width + PADDING * 2 >= StatsLayout.WIDE.dp
    val streak = when {
        view.streak == 0 -> null
        wide -> "🔥 " + texts.streak(view.streak)
        else -> "🔥 " + number(view.streak.toLong())
    }
    val header = height >= 54.dp
    Column(modifier = GlanceModifier.fillMaxWidth()) {
        if (header) {
            val streakRoom = if (streak == null) 0.dp else if (wide) width * 0.5f else 44.dp
            Row(modifier = GlanceModifier.fillMaxWidth(), verticalAlignment = Alignment.CenterVertically) {
                Header(texts, texts.title(view), width - streakRoom, GlanceModifier.defaultWeight())
                streak?.let { Words(it, texts.size(it, streakRoom, 13), weight = FontWeight.Bold) }
            }
        }
        if (view.empty) {
            Words(texts.emptyLine(view), texts.sentence(12), lines = 2)
            return@Column
        }
        val count = number(view.solved.toLong())
        val numberRoom = if (wide) width * 0.2f else width * 0.4f
        val aside = if (header || streak == null) 0.dp else 40.dp
        val label = texts.solved(view)
        Row(modifier = GlanceModifier.fillMaxWidth(), verticalAlignment = Alignment.CenterVertically) {
            Words(count, texts.size(count, numberRoom, 28), Brand.number, FontWeight.Bold)
            Spacer(GlanceModifier.width(6.dp))
            if (wide) {
                Words(label, texts.size(label, width * 0.28f, 13))
                Spacer(GlanceModifier.defaultWeight())
                val pieces = "🧩 " + number(view.pieces)
                val time = "⏱\uFE0F " + texts.time(view.seconds)
                Words(pieces, texts.size(pieces, width * 0.2f, 13))
                Spacer(GlanceModifier.width(10.dp))
                Words(time, texts.size(time, width * 0.24f, 13))
            } else {
                Box(modifier = GlanceModifier.defaultWeight()) { Words(label, texts.size(label, width - numberRoom - 6.dp - aside, 12)) }
                if (aside > 0.dp) streak?.let { Words(it, texts.size(it, aside, 13), weight = FontWeight.Bold) }
            }
        }
    }
}

/** 2×2 and the taller ones: the number, the streak under it (pieces and time without one), then whatever more fits */
@Composable
private fun Narrow(texts: StatsTexts, view: StatsView, width: Dp, height: Dp, today: LocalDate) {
    val hasStreak = view.longest > 0
    if (!hasStreak && view.activity == null && height >= TALL_CARDS_FROM) {
        TallCards(texts, view, width, height)
        return
    }
    val cards = height >= CARDS_FROM
    val both = hasStreak && height >= CARDS_FROM + CARD + GAP
    val rest = height - HEAD - (if (both) CARD + GAP else 0.dp) - CARD - GAP * 2
    val calendar = view.activity != null && rest >= width * 0.75f
    Column(modifier = GlanceModifier.fillMaxSize()) {
        Header(texts, texts.title(view), width)
        if (!cards || !calendar) Spacer(GlanceModifier.defaultWeight()) else Spacer(GlanceModifier.height(6.dp))
        Solved(texts, view, width, if (height >= 185.dp) 56 else if (cards) 44 else 34)
        if (!cards) {
            val line = if (hasStreak) streakLine(texts, view) else if (view.empty) null else "🧩 " + texts.pieces(view)
            if (line != null && height >= 96.dp) Words(line, texts.size(line, width, 12, bold = false), Brand.secondary)
        } else {
            if (calendar) {
                Spacer(GlanceModifier.height(GAP))
                Activity(view, width, rest, 8.dp, today, GlanceModifier.defaultWeight())
            } else {
                Spacer(GlanceModifier.defaultWeight())
            }
            if (both || (!hasStreak && !view.empty)) {
                Spacer(GlanceModifier.height(GAP))
                PiecesAndTimeLines(texts, view, width)
            }
            if (hasStreak) {
                Spacer(GlanceModifier.height(GAP))
                StreakCard(texts, view, width)
            }
        }
    }
}

/** A tall narrow widget without a membership: the number, the pieces and the time share the height, a card each */
@Composable
private fun TallCards(texts: StatsTexts, view: StatsView, width: Dp, height: Dp) {
    val room = width - 24.dp
    // What a card leaves the number: a third of the height without the header, the gaps, its padding and the label's line
    val numberSize = (((height - 48.dp) / 3 - 38.dp).value / 1.35f).toInt().coerceIn(24, 50)
    Column(modifier = GlanceModifier.fillMaxSize()) {
        Header(texts, texts.title(view), width)
        Spacer(GlanceModifier.height(GAP))
        Card(GlanceModifier.fillMaxWidth().defaultWeight()) { Number(texts, view, room, numberSize, 14) }
        Spacer(GlanceModifier.height(GAP))
        Card(GlanceModifier.fillMaxWidth().defaultWeight()) { Block(texts, "🧩", R.string.stats_pieces, number(view.pieces), room, 24) }
        Spacer(GlanceModifier.height(GAP))
        Card(GlanceModifier.fillMaxWidth().defaultWeight()) { Block(texts, "⏱\uFE0F", R.string.stats_time, texts.time(view.seconds), room, 24) }
    }
}

/** 4×2: the number beside the pieces and the time; members also the month's days or the year's bars */
@Composable
private fun WideLow(texts: StatsTexts, view: StatsView, width: Dp, height: Dp, today: LocalDate) {
    val strip = if (view.activity != null && height >= 140.dp) (height * 0.24f).coerceIn(26.dp, 54.dp) else 0.dp
    Column(modifier = GlanceModifier.fillMaxSize()) {
        Top(texts, view, width, if (strip > 0.dp) height - strip - GAP else height, GlanceModifier.defaultWeight())
        if (strip > 0.dp) {
            Spacer(GlanceModifier.height(GAP))
            Strip(view, width, strip, today)
        }
    }
}

/** 4×3, 4×4: the same, with the whole calendar or the labelled bars; without a membership the cards grow instead */
@Composable
private fun WideTall(texts: StatsTexts, view: StatsView, width: Dp, height: Dp, today: LocalDate) {
    Column(modifier = GlanceModifier.fillMaxSize()) {
        if (view.activity != null) {
            val footer = view.longest > 0 && height >= 330.dp
            Top(texts, view, width, TOP, GlanceModifier.height(TOP), streak = !footer)
            Spacer(GlanceModifier.height(GAP))
            Activity(view, width, height - TOP - GAP - (if (footer) FOOTER + GAP else 0.dp), 10.dp, today, GlanceModifier.defaultWeight())
            if (footer) {
                Spacer(GlanceModifier.height(GAP))
                StreakFooter(texts, view, width)
            }
        } else {
            Header(texts, texts.title(view), width)
            Spacer(GlanceModifier.height(GAP))
            Card(GlanceModifier.fillMaxWidth().defaultWeight()) { Number(texts, view, width - 24.dp, 64, 17) }
            Spacer(GlanceModifier.height(GAP))
            val half = (width - GAP) / 2
            Row(modifier = GlanceModifier.fillMaxWidth().defaultWeight()) {
                Card(GlanceModifier.defaultWeight().fillMaxHeight()) { Block(texts, "🧩", R.string.stats_pieces, number(view.pieces), half - 24.dp, 26) }
                Spacer(GlanceModifier.width(GAP))
                Card(GlanceModifier.defaultWeight().fillMaxHeight()) { Block(texts, "⏱\uFE0F", R.string.stats_time, texts.time(view.seconds), half - 24.dp, 26) }
            }
        }
    }
}

/** The number on the left, pieces and time in a card on the right */
@Composable
private fun Top(texts: StatsTexts, view: StatsView, width: Dp, height: Dp, modifier: GlanceModifier, streak: Boolean = true) {
    val half = (width - GAP) / 2
    val roomy = height >= 104.dp
    val line = if (streak && view.longest > 0) streakLine(texts, view) else null
    Row(modifier = modifier.fillMaxWidth()) {
        Column(modifier = GlanceModifier.width(half).fillMaxHeight()) {
            Header(texts, texts.title(view), half)
            Spacer(GlanceModifier.defaultWeight())
            Solved(texts, view, half, if (height >= 165.dp) 56 else if (height >= 120.dp) 42 else 34)
            if (roomy && line != null) Words(line, texts.size(line, half, 12, bold = false), Brand.secondary)
        }
        Spacer(GlanceModifier.width(GAP))
        Card(GlanceModifier.width(half).fillMaxHeight()) {
            val room = half - 24.dp
            if (roomy) {
                Block(texts, "🧩", R.string.stats_pieces, number(view.pieces), room, if (height >= 130.dp) 24 else 20)
                Spacer(GlanceModifier.height(6.dp))
                Block(texts, "⏱\uFE0F", R.string.stats_time, texts.time(view.seconds), room, if (height >= 130.dp) 24 else 20)
            } else {
                line?.let { Words(it, texts.size(it, room, 13)) }
                val pieces = "🧩 " + texts.pieces(view)
                val time = "⏱\uFE0F " + texts.time(view.seconds)
                Words(pieces, texts.size(pieces, room, 13))
                Words(time, texts.size(time, room, 13))
            }
        }
    }
}

@Composable
private fun Card(modifier: GlanceModifier, content: @Composable () -> Unit) {
    Column(modifier = modifier.background(ImageProvider(R.drawable.widget_card)).cornerRadius(14.dp).padding(horizontal = 12.dp, vertical = 8.dp), verticalAlignment = Alignment.CenterVertically) { content() }
}

/** A small coral label over its number */
@Composable
private fun Block(texts: StatsTexts, symbol: String, label: Int, value: String, room: Dp, size: Int) {
    val name = symbol + " " + texts.context.getString(label).uppercase(Locale.getDefault())
    Words(name, texts.size(name, room, 10), Brand.coral, FontWeight.Bold)
    Words(value, texts.size(value, room, size), weight = FontWeight.Bold)
}

/** "🔥 5 days in a row", or between two streaks the longest one - never a word about the one that ended */
private fun streakLine(texts: StatsTexts, view: StatsView): String =
    if (view.streak > 0) "🔥 " + texts.streak(view.streak) else "🏅 " + texts.longest(view.longest)

@Composable
private fun StreakCard(texts: StatsTexts, view: StatsView, width: Dp) {
    val line = streakLine(texts, view)
    val room = width - 24.dp
    Card(GlanceModifier.fillMaxWidth().height(CARD)) {
        Words(line, texts.size(line, room, 14), weight = FontWeight.Bold)
        if (view.streak > 0) {
            val longest = texts.longest(view.longest)
            Words(longest, texts.size(longest, room, 11, bold = false), Brand.secondary)
        }
    }
}

@Composable
private fun StreakFooter(texts: StatsTexts, view: StatsView, width: Dp) {
    val line = streakLine(texts, view)
    val room = (width - 24.dp) / 2 - 4.dp
    Row(
        modifier = GlanceModifier.fillMaxWidth().height(FOOTER).background(ImageProvider(R.drawable.widget_card)).cornerRadius(14.dp).padding(horizontal = 12.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Words(line, texts.size(line, if (view.streak > 0) room else width - 24.dp, 14), weight = FontWeight.Bold)
        if (view.streak > 0) {
            Spacer(GlanceModifier.defaultWeight())
            val longest = texts.longest(view.longest)
            Words(longest, texts.size(longest, room, 12, bold = false), Brand.secondary)
        }
    }
}

@Composable
private fun PiecesAndTimeLines(texts: StatsTexts, view: StatsView, width: Dp) {
    val room = width - 24.dp
    val pieces = "🧩 " + texts.pieces(view)
    val time = "⏱\uFE0F " + texts.time(view.seconds)
    Card(GlanceModifier.fillMaxWidth().height(CARD)) {
        Words(pieces, texts.size(pieces, room, 13))
        Words(time, texts.size(time, room, 13))
    }
}

/**
 * The calendar or the labelled bars in a card. The card takes what is left: a launcher may say a few dp more than it
 * gives, and then the picture gets a little smaller instead of losing its last row.
 */
@Composable
private fun Activity(view: StatsView, width: Dp, height: Dp, padding: Dp, today: LocalDate, modifier: GlanceModifier) {
    val density = LocalContext.current.resources.displayMetrics.density
    val activity = view.activity ?: return
    val imageWidth = width - padding * 2
    val imageHeight = height - padding * 2
    val image = if (view.period == StatsPeriod.MONTH) {
        StatsActivityImage.calendar(view.key, activity, today, (imageWidth.value * density).toInt(), (imageHeight.value * density).toInt(), density)
    } else {
        StatsActivityImage.bars(view.key, activity, today, (imageWidth.value * density).toInt(), (imageHeight.value * density).toInt(), density, labels = true)
    }
    Box(modifier = modifier.fillMaxWidth().background(ImageProvider(R.drawable.widget_card)).cornerRadius(14.dp).padding(padding), contentAlignment = Alignment.Center) {
        Tinted(image, GlanceModifier.fillMaxSize())
    }
}

@Composable
private fun Strip(view: StatsView, width: Dp, height: Dp, today: LocalDate) {
    val density = LocalContext.current.resources.displayMetrics.density
    val activity = view.activity ?: return
    val w = (width.value * density).toInt()
    val h = (height.value * density).toInt()
    val image = if (view.period == StatsPeriod.MONTH) StatsActivityImage.days(view.key, activity, today, w, h) else StatsActivityImage.bars(view.key, activity, today, w, h, density, labels = false)
    Tinted(image, GlanceModifier.fillMaxWidth().height(height))
}

@Composable
private fun Tinted(image: StatsActivityImage?, size: GlanceModifier) {
    if (image == null) return
    Box(modifier = size) {
        Image(provider = ImageProvider(image.quiet), contentDescription = null, modifier = size, contentScale = ContentScale.Fit, colorFilter = ColorFilter.tint(Brand.ink))
        Image(provider = ImageProvider(image.lit), contentDescription = null, modifier = size, contentScale = ContentScale.Fit, colorFilter = ColorFilter.tint(Brand.number))
    }
}

/** A two-line card, the header + number block above the cards, the top half of a tall widget, its streak line */
private val CARD = 52.dp
private val HEAD = 100.dp
private val CARDS_FROM = 158.dp
private val TALL_CARDS_FROM = 260.dp
private val MESSAGE_FROM = 130.dp
private val TOP = 122.dp
private val FOOTER = 40.dp
